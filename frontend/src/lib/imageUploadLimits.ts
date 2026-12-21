/**
 * Client-side upload limits for `ImageUpload`.
 *
 * The backend is the security boundary; these constants only mirror it so the
 * picker can reject a file immediately instead of after a failed round-trip.
 * Keep them in sync with:
 *  - `backend/config/supabase-storage.php` → `image_types` / `max_image_size`
 *    (activity images: the storage drivers' shared allow-list).
 *  - `backend/app/Http/Requests/RegisterRequest.php` → `mimes:jpeg,jpg,png,webp`
 *    and `max:2048` (profile photos).
 */

/** Storage-driver allow-list (5 MB). */
export const DEFAULT_IMAGE_TYPES: readonly string[] = [
  'image/jpeg',
  'image/png',
  'image/gif',
  'image/webp',
]

/** Storage-driver limit in bytes (5120 KB). */
export const DEFAULT_IMAGE_MAX_BYTES = 5 * 1024 * 1024

/** `RegisterRequest`: jpeg/jpg/png/webp — GIF is not accepted. */
export const PROFILE_IMAGE_TYPES: readonly string[] = [
  'image/jpeg',
  'image/png',
  'image/webp',
]

/** `RegisterRequest`: `max:2048` KB. */
export const PROFILE_IMAGE_MAX_BYTES = 2 * 1024 * 1024
