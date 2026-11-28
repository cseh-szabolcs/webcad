import { describe, expect, it, vi } from 'vitest';
import samplePlan from '../__fixtures__/sample-plan.json';
import { AddLineCommand } from '../editor/commands/AddLineCommand';
import { applyDocumentPatch, diffDocuments, type DocumentPatch } from '../editor/commands/DocumentPatch';
import { DocumentHistory } from '../editor/commands/DocumentHistory';
import { CadApiError } from './CadApiClient';
import { parseDocument } from './CadSerializer';
import { createPlanSaver, SAVE_DELAY_MS, SAVE_RETRY_MAX_MS, SAVE_RETRY_MIN_MS, type SaveStatus } from './PlanSaver';

/** Timers driven by hand: `run` fires what is due after `ms`. */
function fakeTimers() {
    let now = 0;
    const pending = new Map<number, { at: number; callback: () => void }>();
    let next = 1;
    return {
        timers: {
            setTimeout(callback: () => void, ms: number) {
                pending.set(next, { at: now + ms, callback });
                return next++;
            },
            clearTimeout(handle: unknown) {
                pending.delete(handle as number);
            },
        },
        run(ms: number) {
            now += ms;
            for (const [handle, { at, callback }] of [...pending]) {
                if (at <= now) {
                    pending.delete(handle);
                    callback();
                }
            }
        },
    };
}

/** A save the test resolves or rejects itself. */
function controlledSave() {
    const calls: { patches: DocumentPatch[]; resolve: () => void; reject: (error: unknown) => void }[] = [];
    const save = vi.fn(
        (patches: DocumentPatch[]) =>
            new Promise<void>((resolve, reject) => {
                calls.push({ patches, resolve, reject });
            }),
    );
    return { save, calls };
}

const layerId = samplePlan.layers[0].id;
const drawLine = (history: DocumentHistory, x = 0) => history.execute(new AddLineCommand(layerId, { x, y: 0 }, { x: x + 1, y: 1 }));
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

function setUp() {
    const history = new DocumentHistory(parseDocument(samplePlan));
    const clock = fakeTimers();
    const { save, calls } = controlledSave();
    const saver = createPlanSaver(history, save, clock.timers);
    const statuses: SaveStatus[] = [];
    saver.subscribe(() => statuses.push(saver.getState().status));
    return { history, clock, save, calls, saver, statuses };
}

describe('createPlanSaver', () => {
    it('sends a run of changes after the delay as one request', async () => {
        const { history, clock, calls, saver, statuses } = setUp();
        const start = history.document;

        drawLine(history, 0);
        drawLine(history, 10);
        expect(saver.getState()).toEqual({ status: 'pending', unsaved: 2 });
        clock.run(SAVE_DELAY_MS - 1);
        expect(calls).toHaveLength(0);
        clock.run(1);

        expect(calls).toHaveLength(1);
        // The patches, applied in order, give the document as it is now
        const [first, second] = calls[0].patches;
        const once = applyDocumentPatch(start, first)!.document;
        expect(applyDocumentPatch(once, second)!.document).toEqual(history.document);
        expect(saver.getState()).toEqual({ status: 'saving', unsaved: 2 });

        calls[0].resolve();
        await settle();
        expect(saver.getState()).toEqual({ status: 'saved', unsaved: 0 });
        // Told twice while pending: the count of unsaved changes went up
        expect(statuses).toEqual(['pending', 'pending', 'saving', 'saved']);
    });

    it('also saves undo and redo', () => {
        const { history, clock, calls } = setUp();
        drawLine(history);
        history.undo();
        history.redo();
        clock.run(SAVE_DELAY_MS);

        expect(calls[0].patches).toHaveLength(3);
        expect(calls[0].patches[1].removedElementIds).toHaveLength(1);
    });

    it('leaves what another collaborator did to them', () => {
        const { history, clock, save, saver } = setUp();
        const other = new DocumentHistory(history.document);
        drawLine(other);
        const patch = diffDocuments(history.document, other.document, [])!;

        history.applyRemote(applyDocumentPatch(history.document, patch)!, 'someone');
        clock.run(SAVE_DELAY_MS);

        expect(save).not.toHaveBeenCalled();
        expect(saver.getState().status).toBe('saved');
    });

    it('keeps one request out at a time and sends what came meanwhile next', async () => {
        const { history, clock, calls } = setUp();
        drawLine(history, 0);
        clock.run(SAVE_DELAY_MS);
        drawLine(history, 10);
        clock.run(SAVE_DELAY_MS);
        expect(calls).toHaveLength(1);

        calls[0].resolve();
        await settle();
        clock.run(SAVE_DELAY_MS);

        expect(calls).toHaveLength(2);
        expect(calls[1].patches).toHaveLength(1);
    });

    it('tries a failed save again, later each time, with the changes in their order', async () => {
        const { history, clock, calls, saver } = setUp();
        drawLine(history, 0);
        clock.run(SAVE_DELAY_MS);
        calls[0].reject(new TypeError('Failed to fetch'));
        await settle();
        expect(saver.getState()).toEqual({ status: 'retrying', unsaved: 1 });

        drawLine(history, 10);
        clock.run(SAVE_RETRY_MIN_MS);
        expect(calls).toHaveLength(2);
        expect(calls[1].patches).toEqual([...calls[0].patches, expect.anything()]);

        calls[1].reject(new CadApiError(503, 'unavailable'));
        await settle();
        clock.run(SAVE_RETRY_MIN_MS);
        expect(calls).toHaveLength(2);
        clock.run(SAVE_RETRY_MIN_MS);
        expect(calls).toHaveLength(3);

        calls[2].resolve();
        await settle();
        expect(saver.getState()).toEqual({ status: 'saved', unsaved: 0 });
    });

    it('stops at a conflict and keeps the changes as unsaved', async () => {
        const { history, clock, calls, saver } = setUp();
        drawLine(history);
        clock.run(SAVE_DELAY_MS);
        calls[0].reject(new CadApiError(409, 'conflict'));
        await settle();

        drawLine(history, 10);
        clock.run(2 * SAVE_RETRY_MAX_MS);

        expect(calls).toHaveLength(1);
        expect(saver.getState()).toEqual({ status: 'conflict', unsaved: 2 });
    });

    it('sends nothing once closed', () => {
        const { history, clock, save, saver } = setUp();
        drawLine(history);
        saver.close();
        clock.run(SAVE_DELAY_MS);
        drawLine(history, 10);
        clock.run(SAVE_DELAY_MS);

        expect(save).not.toHaveBeenCalled();
    });
});
