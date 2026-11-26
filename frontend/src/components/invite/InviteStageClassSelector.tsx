import { useTranslation } from 'react-i18next'

export interface InviteStageOption {
  id: number
  name: string
}

export interface InviteClassOption {
  id: number
  name: string
  stage_id?: number | null
}

interface InviteStageClassSelectorProps {
  /** Church-scoped stages returned by the token-authorized invite endpoint. */
  stages: InviteStageOption[]
  /** Church-scoped classes returned by the token-authorized invite endpoint. */
  classes: InviteClassOption[]
  /** Stage pinned by the invitation. When set the member cannot change it. */
  pinnedStageId: number | null
  /** Display name of the pinned stage (server-provided). */
  pinnedStageName?: string | null
  selectedStageId: number | null
  selectedClassId: number | null
  onStageChange: (stageId: number | null) => void
  onClassChange: (classId: number | null) => void
  disabled?: boolean
}

/**
 * Dependent stage → class picker for member invitations.
 *
 * The invitation is authoritative: a pinned stage is rendered read-only and
 * classes are restricted to that stage. Nothing here is a security boundary —
 * the register endpoint re-validates every selected id against the invite's
 * church and stage.
 */
export default function InviteStageClassSelector({
  stages,
  classes,
  pinnedStageId,
  pinnedStageName,
  selectedStageId,
  selectedClassId,
  onStageChange,
  onClassChange,
  disabled = false,
}: InviteStageClassSelectorProps) {
  const { t } = useTranslation()

  const stageLocked = pinnedStageId !== null
  const effectiveStageId = pinnedStageId ?? selectedStageId
  const classesForStage = effectiveStageId === null
    ? []
    : classes.filter((classe) => Number(classe.stage_id) === effectiveStageId)

  const lockedStageName = pinnedStageName
    ?? stages.find((stage) => stage.id === pinnedStageId)?.name
    ?? null

  return (
    <div className="rounded-lg border border-primary-200 bg-primary-50 p-4 dark:bg-primary-900/20">
      <h3 className="mb-4 text-sm font-medium text-primary-800 dark:text-primary-300">
        {t('auth.selectStageClass')}
      </h3>

      <div className="mb-4">
        <label className="label" htmlFor="invite-stage">
          {t('qr.stageLabel')}
        </label>

        {stageLocked ? (
          <p
            id="invite-stage"
            className="input-field w-full text-muted"
            aria-readonly="true"
          >
            {lockedStageName ?? t('structure.noStages')}
          </p>
        ) : stages.length === 0 ? (
          <p className="text-sm text-muted">{t('structure.noStages')}</p>
        ) : (
          <select
            id="invite-stage"
            className="input-field w-full"
            value={selectedStageId ?? ''}
            disabled={disabled}
            onChange={(event) => {
              const value = event.target.value
              const stageId = value === '' ? null : Number(value)
              onStageChange(stageId)
              // A class always belongs to exactly one stage: reset it.
              onClassChange(null)
            }}
          >
            <option value="" disabled>
              {t('structure.selectStageFirst')}
            </option>
            {stages.map((stage) => (
              <option key={stage.id} value={stage.id}>
                {stage.name}
              </option>
            ))}
          </select>
        )}
      </div>

      <div>
        <label className="label" htmlFor="invite-class">
          {t('qr.classLabel')}
        </label>

        {effectiveStageId === null ? (
          <select id="invite-class" className="input-field w-full" disabled value="">
            <option value="">{t('structure.selectStageFirst')}</option>
          </select>
        ) : classesForStage.length === 0 ? (
          <p className="text-sm text-muted">{t('structure.noClasses')}</p>
        ) : (
          <select
            id="invite-class"
            className="input-field w-full"
            value={selectedClassId ?? ''}
            disabled={disabled}
            onChange={(event) => {
              const value = event.target.value
              onClassChange(value === '' ? null : Number(value))
            }}
          >
            <option value="" disabled>
              {t('structure.selectClass')}
            </option>
            {classesForStage.map((classe) => (
              <option key={classe.id} value={classe.id}>
                {classe.name}
              </option>
            ))}
          </select>
        )}
      </div>
    </div>
  )
}
