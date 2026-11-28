import { useTranslation } from 'react-i18next';
import type { SaveState } from 'app/cad/persistence/PlanSaver';

/** Whether the changes made here are saved, as a dot and a word; at a conflict a button to load the plan anew. */
export function SaveStatus({ state }: { state: SaveState }) {
    const { t } = useTranslation();
    const label = t(`save.${state.status}`);
    const title = t(`save.${state.status}Title`);

    return (
        <span className={`save-status save-status-${state.status}`} title={title} role="status" aria-label={title}>
            <span className="save-dot" aria-hidden="true" />
            {label}
            {state.status === 'conflict' && (
                <button type="button" onClick={() => window.location.reload()} title={t('save.reloadTitle')}>
                    {t('save.reload')}
                </button>
            )}
        </span>
    );
}
