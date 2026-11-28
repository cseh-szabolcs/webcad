import { useEffect, useState } from 'react';
import type { DocumentHistory } from 'app/cad/editor/commands/DocumentHistory';
import type { CadApiClient } from 'app/cad/persistence/CadApiClient';
import { createPlanSaver, type SaveState } from 'app/cad/persistence/PlanSaver';

const SAVED: SaveState = { status: 'saved', unsaved: 0 };

/**
 * Saves the changes made here to the history's plan (see `createPlanSaver`) and warns before the
 * page is left while some are not saved yet. `planId` null means there is nothing to save to (no
 * plan, or generated data).
 */
export function usePlanSaver(api: CadApiClient, planId: string | null, history: DocumentHistory | null): SaveState {
    const [state, setState] = useState<SaveState>(SAVED);

    useEffect(() => {
        if (planId === null || history === null) {
            return;
        }
        const saver = createPlanSaver(history, (patches) => api.savePlanChanges(planId, patches));
        const update = () => setState(saver.getState());
        saver.subscribe(update);
        update();
        // What a conflict holds cannot be saved anyway, so leaving (or reloading) is not held up for it
        const onBeforeUnload = (event: BeforeUnloadEvent) => {
            const { status } = saver.getState();
            if (status !== 'saved' && status !== 'conflict') {
                event.preventDefault();
            }
        };
        window.addEventListener('beforeunload', onBeforeUnload);
        return () => {
            window.removeEventListener('beforeunload', onBeforeUnload);
            saver.close();
            setState(SAVED);
        };
    }, [api, planId, history]);

    return state;
}
