Plans: storage, versions, document
==================================

Decisions and pitfalls; the fields themselves are in the entities (`src/Plan/Entity`). The
concept and its history are in `docs/todo/setup.md` ("Dokumentpersistenz", German).

Decisions
---------

- **Relational, one entity per object**, mirroring the editor's document model, instead of one
  JSON document per version: it fits the editor's commands, which report the changed element
  ids, and allows saving only what changed later. Display values (radius, `closed`, control
  vectors) are columns of the element subclass too (single table inheritance, so nullable in the
  database, never in PHP). A new display value is a field (schema rebuilt, see `tenancy.md`; a
  migration once they are back), a field of its `…ElementDto` and an argument of the element's
  `reshape()`, through which saving changes it (see "Saving").
- **Floor → layer → element:** a `Floor` (storey) is the top of the contents, a `Layer` belongs
  to a floor and every `Element` to a layer (both not null). Every floor has a layer `0`, and layer
  names are unique within a floor whatever the case; the editor's `CadSerializer` checks that,
  the backend only that the references exist (`PlanFactory`). A layer carries what its elements
  are drawn with while they have no style (`color`, `linetype`, `lineweight` in 1/100 mm,
  `transparency`), a `description`,
  and `visible`/`locked`. An `Element` may set each of the four itself (nullable columns, set by
  `Element::setAppearance`; null takes the style's or the layer's value). An `ElementStyle` holds
  the same four, each nullable, and a `fillColor`. `Floor` has a UUID key like the other contents, not an integer id.
- **Versioned:** the contents belong to a `PlanVersion`. A plan always has a **draft**, which the
  editor works on, and after the first publish a **head**. Publishing (the action comes later) is
  `$plan->publish($copier->copy($plan->getDraft()), $name)`: the copy becomes the head with the
  next number; earlier heads stay as history, the draft stays.
- **Plan vs. plan document:** `Plan` is only the frame (project, name, draft/head, versions;
  later `PlanDto` for `GET /api/plans/{id}`). The *plan document* is the drawing of one version
  as a whole, the editor's `CadDocument`. It has no entity, as it is stored spread over the
  content entities; it exists only as `PlanDocumentDto`, built by `PlanDocumentReader`, taken
  apart by `PlanFactory`, sent by `GET /api/plans/{id}/document` with the revision as ETag.
  `schemaVersion` belongs to this wire format, not to the database.
- **Copies go through the document**, not `__clone`: `PlanVersionCopier` reads a version and
  builds it again with `PlanFactory::createVersion`, because only that rewrites the references
  between the copies (fresh UUIDv7 everywhere, shared vertices stay shared). It copies the stored
  state, so flush first.

Pitfalls
--------

- `plan.draft_id`/`head_id` and `plan_version.plan_id` refer to each other, so draft and head are
  `SET NULL` on delete; otherwise deleting a plan is blocked by the versions it cascades to.
- `PlanUnit` lives in `Enum/`, not `Entity/`: `EntityMappingTest` treats every file there as an
  entity (or embeddable, like `Vector2`).
- A read must stay at one query per kind of content (`ElementRepository` fetch-joins the polyline
  vertices; floors and layers are a query each); `PlanDocumentReaderTest` counts them.
- A polyline's arcs are a `bulge` per row of `plan_polyline_vertex` (the segment that starts at
  that position; DXF bulge, 0 = straight). The document always carries `bulges`, as long as
  `vertexIds`; `PolylineElementDto` validates the length.
- The sample plan exists twice, `fixtures/plans/sample-plan.json` (backend: source of
  `app:fixture:create`, expected document of the API tests) and
  `depts/editor/src/cad/__fixtures__/sample-plan.json` (editor tests), because the `php`
  container cannot see `depts/`. **Keep them byte-identical.** Its ids are numbered fixture UUIDs
  (`00000000-0000-7000-8000-000000000NNN`: vertices 001+, elements 101+, layers 201+, groups
  301+, styles 401+, floors 501+), readable names in `name` and the editor's `sampleIds.ts`.
- `app:fixture:create` is a console command registered only in dev and test (`#[When]`), never in
  prod: it **drops the selected tenant's database** (`TenantProvisioner::reset`) before creating
  the sample plan under `DEV_PLAN_ID`, the id the editor loads in dev.
- `PlanVersionCopier` is used by no service before the publish action exists, so the container
  drops it; tests build it by hand.
- `PolylineElement::reshape` changes the `plan_polyline_vertex` rows of the positions that stay
  instead of replacing them: their key is (polyline, position), and Doctrine inserts before it
  deletes, so a new row at a position still taken would collide.
- `ElementRepository::shiftPositions` is a DQL `UPDATE`: entities already loaded keep their old
  `position` in memory. Harmless as long as nothing sets the position of a loaded element itself
  (the patcher only sets that of the ones it adds); and a UUID list is bound as
  `ArrayParameterType::BINARY` of `toBinary()` values, as `UuidType::NAME` does not apply to arrays.

The `json_document` type
------------------------

`src/Core/Doctrine/JsonDocumentType` stores any object as JSON with its class name under
`"#type"` (a Doctrine type does not know the property it converts). It is unused for now, kept
for values better stored as one document. **Moving or renaming a class stored this way needs a
data migration of `"#type"`.** It needs the app's serializer, so `JsonDocumentTypeRegistrar`
registers an instance from `Kernel::boot()`. Element display values were stored this way until
`migrations/Tenant/Version20261029231058.php` moved them to columns.

Saving
------

The editor saves its own changes to the **draft** (`docs/architecture/collaboration.md`, "Saving",
says why only its own): `PATCH /api/plans/{id}/document` with a list of `PlanDocumentPatchDto`, the
editor's `DocumentPatch` without `planId` and `changedElementIds` (`toSavedPatch` in
`CadApiClient`). `UpdatePlanDocumentController` → `UpdatePlanDocumentCommand` →
`UpdatePlanDocumentHandler`, which locks the draft's row (`PESSIMISTIC_WRITE`, so two saves of one
plan wait for each other) and hands each patch to `PlanDocumentPatcher`. All of a request are saved
or none (the `doctrine_transaction` middleware); the answer is `204`.

- **Ids come from the editor:** what a patch adds is stored under the id the editor made
  (`crypto.randomUUID()`), so editor, collaborators and database name the same thing. Unlike
  `PlanFactory`, which gives every entity a fresh id.
- **Upserts:** a vertex, group, style, layer or element the version has is changed through its
  entity's methods (`moveTo`, `rename`, `change`, `place`, `setAppearance`, `reshape`), anything else is
  created. An element keeps its type: the editor gives a replacement a new id.
- **Order:** a new layer or element goes behind the one its `after` names (null: first; unknown:
  last); a changed one stays where it is. Layers are few and renumbered in PHP. Elements take
  `position + 1` of the one they follow, and only if that is taken do the ones behind move
  (`ElementRepository::shiftPositions`), so appending, the usual case, writes no other row.
  Positions may have gaps and go below 0; only their order counts.
- **Checks (409):** like the editor's `applyDocumentPatch`, a patch after which an element would
  use a vertex, layer, group or style that is not there, or a layer a floor that is not there, is
  refused as a whole (`PlanPatchConflictException`). Removing something an element outside the patch
  still uses is refused too, instead of letting the foreign keys delete the element (`CASCADE`) or
  unlink it (`SET NULL`). Unknown ids to remove are ignored, as in the editor.
- **Revision:** every patch bumps `PlanVersion::$revision` (the ETag of the `GET`). Nothing compares
  it yet (no `If-Match`): with several editors saving their own changes, each save would conflict.
- The patcher flushes after each patch, so the next one of a request finds the entities and
  positions of the one before in the database (its queries do not see unflushed changes).

Planned and open
----------------

Planned: `User`, `ProjectMember`, REST API under `/api/projects` and
`/api/plans/{id}/versions`; using the revision to repair drift between editors. Real-time
collaboration is out of scope for V1. To be decided before complex editing tools: coordinate
units and precision, when a snap becomes a real shared-vertex connection, how transforms and
groups are stored, and document schema versioning/migrations.
