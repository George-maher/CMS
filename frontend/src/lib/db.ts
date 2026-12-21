import { openDB, type IDBPDatabase } from 'idb'

const DB_NAME = 'church-manager'
// v2: legacy queue items stored a bearer token in IndexedDB. The upgrade
// strips that field; credentials now live only in memory.
const DB_VERSION = 2

export interface SyncQueueItem {
  id?: number
  operation: 'create' | 'update' | 'delete'
  endpoint: string
  method: 'POST' | 'PUT' | 'PATCH' | 'DELETE'
  body: unknown
  /**
   * `abandoned` is a terminal dead-letter state. An item reaches it only after
   * exhausting MAX_RETRIES, and it is deliberately never selected again.
   *
   * Without it, an exhausted item stayed `failed`, was re-read by
   * getPendingSyncItems() on every single sync run, and retried forever — a
   * poison item that could never drain and grew the queue indefinitely.
   */
  status: 'pending' | 'processing' | 'failed' | 'completed' | 'abandoned'
  retries: number
  createdAt: number
  updatedAt: number
}

export interface CacheEntry {
  key: string
  data: unknown
  churchId: number | null
  timestamp: number
}

let dbPromise: Promise<IDBPDatabase> | null = null

function getDb(): Promise<IDBPDatabase> {
  if (!dbPromise) {
    dbPromise = openDB(DB_NAME, DB_VERSION, {
      upgrade(db, oldVersion, _newVersion, transaction) {
        if (!db.objectStoreNames.contains('syncQueue')) {
          const queue = db.createObjectStore('syncQueue', { keyPath: 'id', autoIncrement: true })
          queue.createIndex('status', 'status', { unique: false })
          queue.createIndex('createdAt', 'createdAt', { unique: false })
        } else if (oldVersion < 2) {
          // Delete legacy persisted bearer tokens in place. The upgrade
          // transaction stays alive while the cursor walks the store.
          const queue = transaction.objectStore('syncQueue')
          void queue.openCursor().then(async (first) => {
            let cursor = first
            while (cursor) {
              const record = { ...(cursor.value as Record<string, unknown>) }
              if ('token' in record) {
                delete record.token
                await cursor.update(record)
              }
              cursor = await cursor.continue()
            }
          })
        }
        if (!db.objectStoreNames.contains('cache')) {
          const cache = db.createObjectStore('cache', { keyPath: 'key' })
          cache.createIndex('churchId', 'churchId', { unique: false })
        }
      },
    })
  }
  return dbPromise
}

export async function addToSyncQueue(item: Omit<SyncQueueItem, 'id' | 'createdAt' | 'updatedAt'>): Promise<number> {
  const db = await getDb()
  const now = Date.now()
  // Defensive strip: even if an older caller still passes `token`, it must
  // never be persisted.
  const safe: Record<string, unknown> = { ...item, createdAt: now, updatedAt: now }
  delete safe.token
  return db.add('syncQueue', safe) as Promise<number>
}

/**
 * Open the database (triggering the v2 upgrade) and strip any legacy `token`
 * field from queued rows. Safe to call repeatedly.
 */
export async function purgeLegacyStoredTokens(): Promise<void> {
  const db = await getDb()
  const tx = db.transaction('syncQueue', 'readwrite')
  let cursor = await tx.store.openCursor()
  while (cursor) {
    const record = { ...(cursor.value as Record<string, unknown>) }
    if ('token' in record) {
      delete record.token
      await cursor.update(record)
    }
    cursor = await cursor.continue()
  }
  await tx.done
}

export async function getPendingSyncItems(): Promise<SyncQueueItem[]> {
  const db = await getDb()
  const index = db.transaction('syncQueue').store.index('status')
  const pending = await index.getAll('pending')
  const failed = await index.getAll('failed')
  return [...pending, ...failed]
}

export async function updateSyncItem(id: number, updates: Partial<SyncQueueItem>): Promise<void> {
  const db = await getDb()
  const tx = db.transaction('syncQueue', 'readwrite')
  const item = await tx.store.get(id)
  if (item) {
    Object.assign(item, updates, { updatedAt: Date.now() })
    await tx.store.put(item)
  }
  await tx.done
}

export async function markSyncCompleted(id: number): Promise<void> {
  await updateSyncItem(id, { status: 'completed' })
}

export async function markSyncFailed(id: number, retries: number): Promise<void> {
  await updateSyncItem(id, { status: 'failed', retries })
}

/**
 * Move an item to the terminal dead-letter state so it is never retried again.
 * The record is kept for diagnostics rather than deleted, so a failed write is
 * not silently lost.
 */
export async function markSyncAbandoned(id: number, retries: number): Promise<void> {
  await updateSyncItem(id, { status: 'abandoned', retries })
}

export async function clearCompletedSyncItems(): Promise<void> {
  const db = await getDb()
  const tx = db.transaction('syncQueue', 'readwrite')
  let cursor = await tx.store.index('status').openCursor('completed')
  while (cursor) {
    cursor.delete()
    cursor = await cursor.continue()
  }
  await tx.done
}

/**
 * Total number of retained records, INCLUDING terminal ones.
 *
 * This is deliberately not "how many are still waiting". `abandoned` items are
 * kept forever so a failed write is not silently lost, and `completed` items
 * survive until the next purge pass; both are retained records. Use
 * {@link getActionableSyncCount} for anything user-facing.
 */
export async function getSyncQueueLength(): Promise<number> {
  const db = await getDb()
  return db.count('syncQueue')
}

/**
 * Number of items that can still make progress: `pending` + `failed`.
 *
 * Excludes `completed` (already sent) and `abandoned` (terminal dead-letter,
 * never re-selected). This is what the "N change(s) waiting to sync" banner
 * must show — counting an abandoned item produced a permanent, unsatisfiable
 * amber banner, because nothing the user did could ever drain it.
 */
export async function getActionableSyncCount(): Promise<number> {
  const db = await getDb()
  const index = db.transaction('syncQueue').store.index('status')
  const pending = await index.count('pending')
  const failed = await index.count('failed')
  return pending + failed
}

export async function cachePut(key: string, data: unknown, churchId: number | null): Promise<void> {
  const db = await getDb()
  await db.put('cache', { key, data, churchId, timestamp: Date.now() })
}

export async function cacheGet<T>(key: string): Promise<T | undefined> {
  const db = await getDb()
  const entry = await db.get('cache', key)
  return entry?.data as T | undefined
}

export async function cacheDelete(key: string): Promise<void> {
  const db = await getDb()
  await db.delete('cache', key)
}

export async function cacheClearChurch(churchId: number): Promise<void> {
  const db = await getDb()
  const tx = db.transaction('cache', 'readwrite')
  let cursor = await tx.store.index('churchId').openCursor(churchId)
  while (cursor) {
    cursor.delete()
    cursor = await cursor.continue()
  }
  await tx.done
}

export async function clearAllData(): Promise<void> {
  const db = await getDb()
  await db.clear('syncQueue')
  await db.clear('cache')
}

export async function deleteDatabase(): Promise<void> {
  dbPromise = null
  indexedDB.deleteDatabase(DB_NAME)
}
