import { diffDocuments, type DocumentPatch } from '../editor/commands/DocumentPatch';
import type { DocumentHistory } from '../editor/commands/DocumentHistory';
import { CadApiError } from './CadApiClient';

/** How long after a change the saver waits for more before it sends, so a quick run goes in one request. */
export const SAVE_DELAY_MS = 400;
/** The first wait before a failed save is tried again; it doubles up to `SAVE_RETRY_MAX_MS`. */
export const SAVE_RETRY_MIN_MS = 1000;
export const SAVE_RETRY_MAX_MS = 30_000;

/**
 * `saved`: nothing open; `pending`: changes wait for the delay; `saving`: a request is out;
 * `retrying`: the last one failed (no connection, server error) and is tried again; `conflict`: the
 * backend refused the changes as not fitting the stored plan, so nothing more is sent until reload.
 */
export type SaveStatus = 'saved' | 'pending' | 'saving' | 'retrying' | 'conflict';

export interface SaveState {
    status: SaveStatus;
    /** Changes made here that the backend does not have yet. */
    unsaved: number;
}

export interface PlanSaver {
    getState(): SaveState;
    subscribe(listener: () => void): () => void;
    /** Stops listening and sending; a request already out still completes. */
    close(): void;
}

export interface PlanSaverTimers {
    setTimeout(callback: () => void, ms: number): unknown;
    clearTimeout(handle: unknown): void;
}

/**
 * Saves every change made here (a command, undo, redo; `origin` null) as the `DocumentPatch` it
 * makes, in order, with one request out at a time; what came in from another collaborator is
 * theirs to save. Changes made while a request is out go in the next one.
 */
export function createPlanSaver(
    history: DocumentHistory,
    save: (patches: DocumentPatch[]) => Promise<void>,
    timers: PlanSaverTimers = { setTimeout: (callback, ms) => window.setTimeout(callback, ms), clearTimeout: (handle) => window.clearTimeout(handle as number) },
): PlanSaver {
    const listeners = new Set<() => void>();
    let queue: DocumentPatch[] = [];
    let inFlight: DocumentPatch[] | null = null;
    let timer: unknown = null;
    let failures = 0;
    let conflict = false;
    let closed = false;
    let state: SaveState = { status: 'saved', unsaved: 0 };

    const update = () => {
        const unsaved = queue.length + (inFlight?.length ?? 0);
        const status: SaveStatus = conflict
            ? 'conflict'
            : inFlight !== null
              ? 'saving'
              : failures > 0
                ? 'retrying'
                : unsaved > 0
                  ? 'pending'
                  : 'saved';
        if (status !== state.status || unsaved !== state.unsaved) {
            state = { status, unsaved };
            listeners.forEach((listener) => listener());
        }
    };

    const send = () => {
        timer = null;
        if (closed || conflict || inFlight !== null || queue.length === 0) {
            return;
        }
        const patches = queue;
        queue = [];
        inFlight = patches;
        update();
        save(patches).then(
            () => {
                inFlight = null;
                failures = 0;
                schedule(SAVE_DELAY_MS);
                update();
            },
            (error: unknown) => {
                inFlight = null;
                // Back to the front, so the order stays as made
                queue = [...patches, ...queue];
                if (error instanceof CadApiError && error.status >= 400 && error.status < 500 && error.status !== 408 && error.status !== 429) {
                    conflict = true;
                    console.warn('[save] The backend refused the changes; reload the plan.', error);
                } else {
                    failures++;
                    schedule(Math.min(SAVE_RETRY_MIN_MS * 2 ** (failures - 1), SAVE_RETRY_MAX_MS));
                }
                update();
            },
        );
    };

    const schedule = (ms: number) => {
        if (closed || conflict || inFlight !== null || timer !== null || queue.length === 0) {
            return;
        }
        timer = timers.setTimeout(send, ms);
    };

    const unsubscribe = history.subscribe(({ before, document, changedElementIds, origin }) => {
        if (origin !== null) {
            return;
        }
        const patch = diffDocuments(before, document, changedElementIds);
        if (patch) {
            queue.push(patch);
            schedule(SAVE_DELAY_MS);
            update();
        }
    });

    return {
        getState: () => state,
        subscribe(listener) {
            listeners.add(listener);
            return () => listeners.delete(listener);
        },
        close() {
            closed = true;
            unsubscribe();
            if (timer !== null) {
                timers.clearTimeout(timer);
                timer = null;
            }
            listeners.clear();
        },
    };
}
