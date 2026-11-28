import { describe, expect, it, vi } from 'vitest';
import samplePlan from '../__fixtures__/sample-plan.json';
import type { DocumentPatch } from '../editor/commands/DocumentPatch';
import { CadApiClient, CadApiError, toSavedPatch } from './CadApiClient';
import { CadDocumentError, parseDocument } from './CadSerializer';

function respond(body: unknown, init: ResponseInit = {}) {
    return vi.fn<typeof fetch>().mockResolvedValue(new Response(JSON.stringify(body), init));
}

describe('CadApiClient', () => {
    it('loads and parses a plan document', async () => {
        const fetchFn = respond(samplePlan, { headers: { ETag: '"1"' } });
        const client = new CadApiClient('/api', fetchFn);

        const loaded = await client.loadPlanDocument(samplePlan.id);

        expect(fetchFn).toHaveBeenCalledWith(`/api/plans/${samplePlan.id}/document`, expect.anything());
        expect(loaded.document).toEqual(parseDocument(samplePlan));
        expect(loaded.revision).toBe('1');
    });

    it('strips the weak prefix from the ETag', async () => {
        const client = new CadApiClient('/api', respond(samplePlan, { headers: { ETag: 'W/"7"' } }));
        expect((await client.loadPlanDocument('p')).revision).toBe('7');
    });

    it('encodes the plan id', async () => {
        const fetchFn = respond(samplePlan);
        await new CadApiClient('/api', fetchFn).loadPlanDocument('a/b');
        expect(fetchFn).toHaveBeenCalledWith('/api/plans/a%2Fb/document', expect.anything());
    });

    it('loads the collaboration access of a plan', async () => {
        const access = { namespace: 'tenant', room: 'project', userName: 'Erika', token: 'abc' };
        const fetchFn = respond(access);

        expect(await new CadApiClient('/api', fetchFn).loadCollaborationAccess('p/1')).toEqual(access);
        expect(fetchFn).toHaveBeenCalledWith('/api/plans/p%2F1/collaboration', expect.anything());
    });

    it('throws CadApiError with the HTTP status', async () => {
        const client = new CadApiClient('/api', respond({}, { status: 404 }));
        await expect(client.loadPlanDocument('missing')).rejects.toMatchObject({
            constructor: CadApiError,
            status: 404,
        });
    });

    it('rejects an invalid document', async () => {
        const client = new CadApiClient('/api', respond({ ...samplePlan, schemaVersion: 99 }));
        await expect(client.loadPlanDocument('p')).rejects.toBeInstanceOf(CadDocumentError);
    });

    describe('saving', () => {
        const element = parseDocument(samplePlan).elements[0];
        const layer = parseDocument(samplePlan).layers[0];
        const patch: DocumentPatch = {
            planId: samplePlan.id,
            vertices: [{ id: 'v', x: 1, y: 2 }],
            removedVertexIds: ['w'],
            elements: [{ element, after: 'e' }, { element: { ...element, id: 'changed' } }],
            removedElementIds: [],
            groups: [],
            removedGroupIds: [],
            layers: [{ layer }],
            removedLayerIds: [],
            styles: [],
            removedStyleIds: ['s'],
            changedElementIds: ['changed'],
        };

        it('leaves out the plan and what only the renderer needs, and always names `after`', () => {
            const saved = toSavedPatch(patch);
            expect(saved).not.toHaveProperty('planId');
            expect(saved).not.toHaveProperty('changedElementIds');
            expect(saved.elements).toEqual([
                { element, after: 'e' },
                { element: { ...element, id: 'changed' }, after: null },
            ]);
            expect(saved.layers).toEqual([{ layer, after: null }]);
            expect(saved.removedStyleIds).toEqual(['s']);
        });

        it('sends the patches in their order as one PATCH of the document', async () => {
            const fetchFn = vi.fn<typeof fetch>().mockResolvedValue(new Response(null, { status: 204 }));
            const second = { ...patch, removedVertexIds: ['x'] };

            await new CadApiClient('/api', fetchFn).savePlanChanges('p/1', [patch, second]);

            const [url, init] = fetchFn.mock.calls[0];
            expect(url).toBe('/api/plans/p%2F1/document');
            expect(init?.method).toBe('PATCH');
            expect(JSON.parse(init?.body as string)).toEqual({ patches: [toSavedPatch(patch), toSavedPatch(second)] });
        });

        it('throws CadApiError when the backend refuses the changes', async () => {
            const client = new CadApiClient('/api', respond({}, { status: 409 }));
            await expect(client.savePlanChanges('p', [patch])).rejects.toMatchObject({ constructor: CadApiError, status: 409 });
        });
    });
});
