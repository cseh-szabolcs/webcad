# CLAUDE.md – CAD editor

Guidance for work in `depts/editor/`. The repository-wide rules (Docker, backend, workflow) are
in the root `CLAUDE.md`.

## What this is

The CAD editor frontend: Vite + React 19 + TypeScript, Paper.js for rendering, Redux Toolkit
installed (unused). **It is being rebuilt from scratch, closer to AutoCAD behaviour**, in small
steps. So far it loads a plan through the API and displays it (wheel zoom, middle/Space+drag
pan, status line, light/dark mode), has AutoCAD-like object selection, a grid, a UCS icon,
object snap, polar tracking, Ortho, object snap tracking, Dynamic Input, the commands LINIE,
PLINIE (straight segments only), KREIS, BOGEN (three points; around a centre given before or after the start, ending by a point, an angle or a chord length; or over start and end by an angle, a start direction or a radius), ELLIPSE, RECHTECK, SCHIEBEN and SPIEGELN with preview, typed
coordinates and undo/redo, LÖSCHEN, DIFFERENZ and VEREINIG (AutoCAD SUBTRACT and UNION on closed polylines and circles), and grips that edit the selection (the grip modes STRETCH, MOVE,
ROTATE, SCALE, MIRROR with their options Base point, Copy, Undo, Reference, eXit; several hot
grips; a menu of further actions per grip), and layers with a panel on the right (see "Layers").
Every change made here is saved to the plan's draft by itself (see "Saving"). Once the plan is shown, the editor logs in to the
collaboration server, which passes pointers, selections and document changes between the editors (see "Collaboration").

**How it behaves for the user is in `docs/bedienung.md`** (German, every mouse and keyboard
action, per command and mode). Read it before changing an interaction; it is the reference for
prompts, options and keys, which this file does not repeat. Specs per feature (AutoCAD
behaviour) are in `docs/specs/`, what is left of a feature in `docs/todo/`.

### Keeping `docs/bedienung.md` in sync

Update it whenever the controls change. It never states values from
`src/settings/editorSettings.ts` (defaults, start states, colours, px sizes): it names the
setting instead (e.g. "Einstellung `apertureSize`"), so they are kept in one place. New settings
get a row (name, meaning, AutoCAD) in its "Einstellungen" table, without a value. The same goes
for fixed constants in the code (thresholds, tolerances, limits): name the constant and its
file (e.g. "`TIE_TOLERANCE_PX` in `src/cad/editor/snapping/SnapEngine.ts`") instead of its
value; renaming or moving such a constant means updating the guide.

## Running it

**Node tooling runs on the host**, inside `depts/editor/`: `npm run dev`, `npm run build`
(`tsc -b && vite build`, then `build:publish` copies `dist/editor` to `public/editor`, git-ignored), `npm run lint` (oxlint), `npm test` (Vitest; `*.test.ts` next to the
sources, pure code only, no canvas), `npm run generate:api` (see the root `CLAUDE.md`, "API
documentation"). The `editor` container only serves Vite (http://localhost:8081, it runs
`npm run dev:init`). It has its own named volume over `/app/node_modules`, because rolldown,
Vitest and oxlint ship platform-specific native bindings (macOS on the host, Linux musl in the
container): after a dependency change, run `npm install` on the host and
`docker compose restart editor`. `.npmrc` sets `cache=node_modules/.npm-cache`, so npm writes
nothing to `~/.npm`; never install packages globally.

The backend (API and `/socket.io`) is `backendHost()` (`src/backendHost.ts`): `data-backend-host` on
`#root` (the Symfony page, from `EDITOR_BACKEND_HOST`), else `VITE_BACKEND_HOST` (`.env`), else the
editor's own origin. While the plan loads, `LoadingSkeleton` shows the frame as shimmering blocks
(tokens `--skeleton-*` in `index.css`, light and dark); `loadingDelay()` (`src/loadingDelay.ts`:
`data-loading-delay` from `EDITOR_LOADING_DELAY_MS`, else `VITE_LOADING_DELAY_MS`, else 0) keeps it that
many ms longer. Vite proxies `/api` to `http://nginx` (same origin, no CORS); for `npm run dev` on the host set
`API_PROXY_TARGET=http://localhost:8080`. In dev the editor loads the plan
`01994f4e-6f3a-7c2d-9b1e-5a3c2d1e0f42` when the URL names none (`DEV_PLAN_ID` in `App.tsx`,
`?plan=<id>` names another; on the Symfony page (`/{_locale}/plans/{id}/editor`) `data-plan-id` on `#root` names it; `?stress=<count>` shows a generated plan of that many elements
instead, dev only, to measure large drawings: `src/dev/stressPlan.ts`). `src/cad/__fixtures__/sample-plan.json` (unit tests) must stay
byte-identical to the backend's `fixtures/plans/sample-plan.json`; readable names of its ids in
`sampleIds.ts`. `app/*` is a Vite alias for `src/*`. Model coordinates are **mm with Y up**; the
viewport flips Y for the screen.

## Architecture

- **The document model is independent of Paper.js, React and the tools.** The model
  (vertices, elements, floors, layers, groups, styles) is the source of truth; its types in `cad/model`
  are aliases of the generated API schema (`CadDocument` = `ApiSchema['PlanDocument']`, see
  `docs/architecture/api-documentation.md`), only editor-side types (`Point`, `Id`) are its own.
  New elements have `name: null`, ellipses always a `rotation`. **Floor → layer → element:** every
  element is on a layer (`layerId`, never null), every layer on a floor (`floorId`); every floor
  has the layer `0` (`DEFAULT_LAYER_NAME`), layer names are unique per floor whatever the case
  (`CadSerializer` checks both). Floors have no controls yet: the editor shows the first one. Store what the user defined;
  compute what can be derived (midpoints, intersections, bounding boxes, snap candidates,
  selection/hover state are never saved).
- **Layering:** document model → editor core (tools, selection, command history, snapping,
  tracking, overlays) → Paper.js adapter (`PaperRenderer` keeps an `ElementId → paper.Item`
  map for incremental updates). One renderer serves View and Edit mode; Edit mode adds overlays
  on top, and the renderer holds no editing state. **The overlay has its own canvas and
  Paper.js project** above the drawing (same viewport, `pointer-events: none`), so hover and
  previews never repaint the drawing; `activateOverlay()` makes its scope the active one,
  which code creating overlay items through the global `paper` relies on.
- **Every persistent model change goes through a command** (`execute()`/`undo()`). A drag or
  a tool shows a temporary preview and then commits one command (one undo step). Each element
  type gets its own handles (line: endpoints; circle: centre and radius; Bézier: endpoints and
  control handles), not a generic transformer.
- **React is only the UI around the canvas** (toolbar, properties, layer panel, dialogs).
- Target layout `src/cad/{model,geometry,renderer,editor/{tools,commands,snapping,overlays},persistence}`:
  a target, not a mandate to scaffold everything up front.

## Interaction model (decisions and deviations)

The behaviour itself is in `docs/bedienung.md`; these are the decisions code must keep.

- **Selection** follows AutoCAD with deliberately chosen settings: a rectangle only comes from
  press + drag in empty space, a plain click into empty space does nothing; after the release
  the rectangle stays open (zoom and pan still work) until the next click or Enter; the lasso
  needs Alt (⌥) on the press. Noun-verb (pickfirst) and verb-noun ("Objekte wählen:", kept as
  `previous`) both work. Only outlines are hit, never fills; hidden or locked layers are not
  selectable; picking a grouped element picks its group (`selection/grouping.ts`, `expandToUnits`).
- **Commands** start from `ui/ToolPanel.tsx`, a vertical rail left of the drawing (icons from
  `ui/ToolIcon.tsx`; another tool cancels the running command, the same one does nothing; a
  `ToolFlyout` is one button for several methods of a command: it shows the one used last, the
  small button in its corner opens the menu of all beside the rail; KREIS, BOGEN and ELLIPSE have one, their methods are
  `CircleMethod`, `ArcMethod` and `EllipseMethod` (together `CommandMethod`), passed on as
  `startCommand(command, method)`: the tool then asks that way straight away, as its options
  would, and keeps the one it follows as its `method`; another one restarts the command) or by name/alias at "Befehl:"
  (`SelectionEditor.startCommand`); Enter with nothing typed repeats the last command.
  **Right click acts like Enter** everywhere (no context menus yet; tools have no right-click
  hook of their own); ignored while a rectangle or lasso is open or dragged.
- **Keys:** the editor gets the keys, no focus needed; at a point prompt every printable key is
  taken (`canvasInput` prevents its default, App's shortcuts skip `defaultPrevented` keys),
  Ctrl/⌘ shortcuts are not (`EditorKeyEvent.ctrlKey`; AltGr counts as typing). Esc drops typed
  text first and only then cancels.
- **Typed input** (`cad/editor/commandInput.ts`: `parsePointInput`, `resolvePointInput`,
  `matchesKeyword`): `x,y`, `#x,y`, `d<a`, `@dx,dy`, `@d<a`, `@`, direct distance entry; degrees
  counter-clockwise from +X; LASTPOINT starts at 0,0. A keyword matches from its first capital
  on or whole (`sehnenLänge` → `L`), with at least all the capitals it starts with there
  (`BAsispunkt` → `BA`, apart from `BEzug`); options that would clash otherwise (KREIS
  `3P`/`2P`) are compared whole.
- **Cursor per prompt** like AutoCAD: crosshair + pick box without a command, only the pick box
  at "Objekte wählen:", only the crosshair at point prompts (aperture box only with
  `showApertureBox`).
- **Object snap** (`cad/editor/snapping/`): END, MID, CEN, GCE, QUA, INT on the exact geometry
  (bezier midpoint by arc length; intersections exact for segments/circles/arcs, Newton-refined
  for beziers and ellipses). Only points inside the aperture box snap. A centre (and GCE, the
  area centroid of a closed polyline with ≥ 3 vertices) snaps only near the centre and only
  after its curve was passed over in this prompt (`SnapMemory`), never from the curve: a remote
  centre pulled the snap away from the quadrants. Nearest wins, ties within `TIE_TOLERANCE_PX`
  go END > INT > CEN > MID > QUA > GCE; coinciding points merge; hidden layers do not snap,
  locked ones do. Hysteresis and Tab cycling (`candidates`, bands by mode) as in the guide.
- **Snap point preview** (setting `snapPreview`) is **a deliberate deviation from AutoCAD**:
  markers for all snap points of the object under the aperture, or of the innermost closed
  element the cursor came in over (`SnapEngine.previewPoints`, cached per element).
- **Polar tracking** (`cad/editor/tracking/PolarTracking.ts`), **Ortho** (`tracking/ortho.ts`)
  and **object snap tracking** (`tracking/ObjectSnapTracking.ts`) apply where no snap point is
  found. Precedence: snap > grip of the selection (only while a grip is edited) > OTRACK crossing > nearer of single tracking path and polar path
  (`polarWins`) > Ortho; typed coordinates win over all. Ortho and POLAR exclude each other
  (`TrackingModes`, `withOrtho`/`withPolar`); Shift switches Ortho over for the moment
  (`SelectionEditor.orthoActive()` = `ortho !== shiftHeld`, settings unchanged). Polar applies
  at the second point (from the base point) and at `next`/`distance` prompts; acquired OTRACK
  points hold for one point prompt. Relative-to-last-segment angles are not built yet.
- **Dynamic Input** (`cad/editor/dynamicInput.ts`, display `ui/DynamicInputLayer.ts`): at a
  prompt with fields the keys go into `DynamicInputState` instead of `input`; typed numbers bind
  the tracked point at once (`dynamicPoint`, applied in `pointAt`, so preview, rubber band,
  click and Enter agree); non-numeric text goes to `submitText` as if typed at the command line.
  A `distance` or an `angle` prompt with a `from` shows that field alone (`DynamicFormat`
  `distance`/`angle`); its typed number goes to the tool as it is, by Enter and by a click
  (`typedPromptValue`), and the snapshot has it as `previewValue`, which a `curve` preview with
  `curveFor` takes instead of the bound point, as a point cannot tell a negative value (BOGEN:
  a clockwise angle, the major arc).
- **Grips** (`selection/grips.ts`, `grips/stretch.ts`, `tools/GripTool.ts`): a click on a grip
  of the pickfirst selection (the pick box touching it; it wins over the element below) makes
  it hot and runs a `GripTool` on it and on the grips made hot before with Shift + click
  (`hotPicked`, kept by position when the grips are rebuilt; Shift + click removes an element
  only away from its grips; Esc first makes them warm), an `EditorTool` with a `next` prompt from
  the grip, so snap, tracking, typed input and Dynamic Input work as in any command. It is no
  command: its id is `GRIP_EDIT`, Enter never repeats it, and the pickfirst selection comes
  back when it ends (also after Esc). A release after dragging the grip gives the point too.
  Enter on its own goes to the next mode (`GRIP_MODES`), and so does Space, which only this
  prompt takes while nothing is typed (`PointPrompt.spaceEnters`; elsewhere it pans). STRETCH
  changes the elements of the hot grip, the other modes the whole selection, about the grip:
  ROTATE at an `angle` prompt, SCALE at a `distance` prompt (the distance is the factor, like
  AutoCAD), MIRROR across the line to the point (the original does not stay). Options are typed
  keywords: another base point; Copy (`keepsOriginals`: every input runs a `CopyCommand` at once,
  Enter then ends, the run becomes one undo step by `combineLast`, also after Esc, like LINIE);
  Undo (last copy or base point); Reference for ROTATE and SCALE (a number or two points, at an
  `angle`/`distance` prompt without `from`); eXit. The tool keeps the index it started with:
  the originals never change while it runs.
  **Elements share no points for editing, like AutoCAD:** a grip has a target per selected
  element at its position and all of them stretch together; any other element that uses a
  moved vertex keeps a copy at the old position (`commands/elementEdits.ts`, also behind
  `MoveCommand`). An arc end or middle redefines the arc through three points. What is left
  is in `docs/todo/Grips_NotImplemented.md`. While a grip is edited, the other grips of the
  selection hold the point like snap points, also with the object snap off (`gripSnap`: after a
  real snap point, before tracking; shown as the hovered grip, no marker). A selection over
  `gripObjectLimit` shows no grips.
  **Grip menu** (`grips/actions.ts`, `ui/GripMenu.ts`): a grip of one element may do more than
  stretch (`GripAction`: `lengthen`, `radius`, `addVertex`, `removeVertex`, `convertToArc`,
  `convertToLine`; the last two of `IMMEDIATE_GRIP_ACTIONS` need no point). The editor opens
  its menu after the cursor rested on it (`gripMenuDelay`, the timer is the editor's like the
  acquire timer) and publishes it in the snapshot; the menu is the one canvas layer that takes
  the pointer, so `pointerLeave` keeps it open and only a move on the canvas off the grip
  closes it. `chooseGripAction` runs the `GripTool` with that action in place of STRETCH, or
  removes the vertex at once. Ctrl on its own goes through the actions (`EditorTool.cycle`,
  which BOGEN uses for the direction of an arc).
- **Grid** (`cad/renderer/grid.ts`, `ui/GridLayer.ts`, with the X axis red and the Y axis
  green, `GridSettings.axes`), **UCS icon** (`cad/renderer/ucsIcon.ts`, `ui/UcsIcon.ts`) and
  **compass** (`ui/ViewCompass.ts`, `GridSettings.compass`) are display only, on layers of their
  own, never in the document, the bounds, picking or snapping. There is only the WCS (no custom
  UCS), so the compass is a static SVG top right: it never gets the viewport, and its switch
  neither redraws the grid (`GridLayer.setGrid` skips it) nor anything else.

## Commands (tools)

Each command is a state machine in `cad/editor/tools/` behind `EditorTool`; names and aliases
come from `cad/editor/commandAliases.json` (see Translations). Prompts, options and messages
are in the guide and the translation files.

| Command (id) | Tool | Result |
|---|---|---|
| SCHIEBEN (`MOVE`) | `MoveTool` | `MoveCommand` (zero displacement does nothing); vertices shared with elements that are not moved are detached (the neighbours keep a copy at the old position), like AutoCAD MOVE |
| SPIEGELN (`MIRROR`) | `MirrorTool` | two points of the mirror line (`reflectionAcross`; the same point twice is refused), a `transform` preview with `keepsOriginals`, then the `keyword` prompt "Quellobjekte löschen?", which keeps that preview: No (the default) runs a `CopyCommand`, Yes a `TransformCommand`, both with the label `MIRROR`. Spec in `docs/specs/MIRROR_Werkzeug_Spezifikation.md` |
| LÖSCHEN (`ERASE`) | `EraseTool` | `EraseCommand`: the pickfirst selection at once, else one object selection, no question asked; Entf, and the Rücktaste while nothing is typed, start it on the selection (`SelectionEditor.keyDown`). With the elements go the vertices no other uses and groups left empty; `undo` puts back only what it removed, each at its old index, so a collaborator's changes in between stay |
| LINIE (`LINE`) | `LineTool` | an `AddLineCommand` per point at once (drawn and snappable); "Zurück" = `DocumentHistory.revertLast`; the run becomes one undo step (`combineLast` → `CompositeCommand`) |
| PLINIE (`PLINE`) | `PolylineTool` | points stay in the tool (not snappable, like AutoCAD); one `AddPolylineCommand` when the command ends in any way, Esc and another tool included |
| KREIS (`CIRCLE`) | `CircleTool` | `AddCircleCommand` as the step's command (`geometry/circle.ts`: `circleThrough`, `circleOnDiameter`) |
| BOGEN (`ARC`) | `ArcTool` | `AddArcCommand`: through three points (`geometry/arc.ts`: `arcThrough` gives centre and direction; the second point is not stored), or around a centre (option "Zentrum" at the start or the second point, resp. an `ArcMethod` `startCenter…`/`centerStart…`): counter-clockwise from the start, ending by a point it ends towards (`arcEndToward`), by the included angle (option "Winkel", an `angle` prompt from the centre: typed, negative = clockwise, full turns dropped, or the direction to a point **measured from +X, not from the start**, like AutoCAD) or by the chord length (option "sehnenLänge", a `distance` prompt from the start, negative = the major arc); the end on the circle is stored. Or over its start and end, which stay as given (option "Endpunkt" at the second point, resp. an `ArcMethod` `startEnd…`): by its centre (only by the option; the arc then ends towards the end), its included angle, the direction it leaves the start in (both `angle` prompts from the start) or its radius (a `distance` prompt from the end, negative = the major arc); `arcCenterOverChord` gives the centre. Enter at the start, resp. the method `continue`, goes on tangentially from what was drawn last, to an end point. Ctrl (`cycle`) switches the direction: **a press, not a hold as in AutoCAD**, as Ctrl + click is a right click on macOS |
| ELLIPSE (`ELLIPSE`) | `EllipseTool` | `AddEllipseCommand`; the first axis stays `radiusX` at its angle even when it is the minor one; `rotation` 0 when axis-aligned; the option "Drehung" gives the other radius as the turn of a circle about the first axis (an `angle` prompt, `MAX_TURN_DEGREES`) |
| RECHTECK (`RECTANG`) | `RectangleTool` | `AddPolylineCommand` (closed, label `RECTANG`), corners by `rectangleCorners`, or by `rectangleOutline` once a mode applies: the options "Drehung" (the angle of the sides) and "Fasen" (two distances that cut every corner, at `distance` prompts without `from`) stay in `DrawingMemory` for the following rectangles, like AutoCAD, and `start()` names them |

| DIFFERENZ (`SUBTRACT`) | `SubtractTool` | `SubtractCommand`: two object selections (the first is the pickfirst selection if there is one; a tool's `highlighted` stays shown during a later `select` prompt), then the area of the second set is taken out of that of the first (`geometry/regionBoolean.ts`: `subtractShapes`). **AutoCAD takes regions, the model has none:** closed polylines (≥ 3 vertices) and circles bound an area (`subtractableShape`), anything else is passed over with a message. All of them are replaced by the exact outlines left (closed polylines with `bulges`, a whole circle a circle) at the place of the first minuend, with its layer, style and name; several outlines (pieces, holes) go into its group or a new one, so a fill does not spare a hole. No preview |
| VEREINIG (`UNION`) | `UnionTool` | `SubtractCommand` without subtrahends and with the label `UNION` (`unionShapes`): one object selection, or the pickfirst selection at once; the objects with an area are replaced by the outlines of their areas taken together, as for DIFFERENZ; fewer than two of them change nothing, like AutoCAD. `tools/areaObjects.ts` has what both tools share (`objectsWithArea`, the message for objects passed over) |

LINIE, PLINIE and BOGEN remember what they drew last in the core's `DrawingMemory`
(`tools/DrawingMemory.ts`; `continueFrom` gives its end and the direction it arrives there in),
so Enter at the first point continues from it: PLINIE from the point, LINIE tangentially after
an arc (only a length is asked for), BOGEN always tangentially (`ArcMethod` `continue`).
It also holds the values Enter takes again as the default of a prompt, shown as `<25.0000>`
(`formatDefault`): the radius of the circle drawn last (KREIS, also doubled for the diameter)
and the length and width given last (RECHTECK); none until given once, gone on reload. RECHTECK's modes (rotation, chamfer) live there too.
New elements get their own vertices, the current layer and no group or style (see "Layers"). What each command still
lacks is in `docs/todo/*_NotImplemented.md` (PLINE arcs with a proposed `bulges` schema in
`Polyline_Draw_NotImplemented.md`), further shortcuts in `docs/todo/Zeichnen_Tastenkuerzel.md`.

## Layers

Spec in `docs/specs/Layer_System_Spezifikation.md`, what is left in `docs/todo/Layer_NotImplemented.md`.

- **Element, then style, then layer:** for each of colour, linetype and lineweight the first that
  is set counts: the element's own (`color`, `linetype`, `lineweight`, `transparency`; null
  overrides nothing, AutoCAD's ByLayer; `model/ElementAppearance.ts`, `BY_LAYER` for new
  elements), else its `ElementStyle`'s (the same four, each optional, and a `fillColor`), else its
  layer's; only a style fills
  (`cad/renderer/elementDisplay.ts`: `elementDisplay`, `layerDisplay`, `LINETYPE_DASHES`; pure).
  The lineweight is one of AutoCAD's, in 1/100 mm like DXF (`LINEWEIGHTS`, typed by the API
  schema), and shows in screen px in proportion to it whatever the zoom (`lineweightStroke`).
  `ElementRenderer.applyDisplay` sets style and opacity; `PaperRenderer.restyle` multiplies the
  opacity while somebody else has the element selected.
- **One visibility switch** (`visible`) instead of AutoCAD's On/Off and Freeze, with the effect
  of Freeze: not drawn, not snapped, not selectable, not in the extents. `locked`: drawn and
  snapped, not selectable.
- **The current layer is editor state per user**, never in the document: `SelectionEditor`
  keeps it (`setCurrentLayer`, `SelectionSnapshot.currentLayerId`), `derive()` keeps it valid with
  `resolveCurrentLayer` (`cad/editor/layers.ts`: a shown layer of the floor, else layer `0`). The
  drawing tools get it as a getter (`layerForNew`), so each `Add…Command` takes the layer current
  when it is made, also within one LINIE run; the previews of new elements are drawn by it
  (`PaperRenderer.applyLayerStyle`). Copies keep the layer of their original. It always shows:
  it cannot be hidden, and making a hidden layer current shows it (one step).
- **Layer changes are commands** (`commands/LayerCommands.ts`: `AddLayerCommand`,
  `UpdateLayerCommand`, which puts back only the properties it changed, `RemoveLayerCommand`, only
  for a layer without elements; all with the label `LAYER`, a `LayerLabel` that no name starts
  yet). They report no changed elements: the renderer follows the layer list
  (`PaperRenderer.updateLayers` by the pure `sceneUpdate.planLayerUpdate`: layers come and go,
  are shown or hidden, the elements of a restyled one are drawn anew; a rebuild only where the
  order of the layers changed).
- **Elements go to another layer** by `ChangeElementLayerCommand` (same file and label): undo
  puts each back where it came from. `SelectionEditor.moveSelectionToLayer` runs it on the
  pickfirst selection, which the panel asks for where a click on a layer would else make it
  current (AutoCAD's layer list). It reports the moved elements as changed; `PaperRenderer`
  takes the item of such an element out first, so it comes back at its place on the new layer.
- **What the selection overrides** changes by `ElementAppearanceCommand` (label `PROPERTIES`; undo
  puts back per element what is still as the command set it), run by
  `SelectionEditor.setSelectionAppearance` on the pickfirst selection. The panel's section
  "Auswahl" shows the common values (`commonAppearance`: undefined where the objects differ).
- **Styles are the user's** (`commands/StyleCommands.ts`, label `STYLE`: `AddStyleCommand`,
  `UpdateStyleCommand`, `RemoveStyleCommand`, which takes the style from its elements, and
  `AssignStyleCommand`; they report the elements that have the style as changed, so the renderer
  needs nothing of its own). `SelectionEditor.addStyle`, `updateStyle`, `removeStyle` and
  `setSelectionStyle` decide by `cad/editor/styles.ts` (names unique in the plan whatever the
  case); `ui/StylePanel.tsx` is the style tab, `ui/PanelFields.tsx` has the fields both tabs use,
  `ui/panelHooks.ts` the document (`usePlanDocument`) and the linetype/lineweight choices.
- **The editor core decides** (`SelectionEditor.addLayer`, `updateLayer`, `removeLayer`), by the
  pure rules of `cad/editor/layers.ts` (`layerNameError`, `nextLayerName`, `removeLayerBlocker`):
  names unique per floor whatever the case, layer `0` keeps its name, layer `0`, the current
  layer and layers with elements stay. A refusal shows on the command line. **Only with no
  command running** (`layersBusy`), like undo: a command counts its own history steps
  (`combineLast`). Switching the current layer among the shown ones is allowed at any time.
- **Panel:** `ui/SidePanel.tsx` is the frame (docked right in `.workspace`, slides in by a width
  transition, its left edge dragged within `layerPanelMinWidth`/`layerPanelMaxWidth`, a toggle
  on that edge, tabs in its head in the style of VS Code, all kept mounted), with the tabs
  `ui/LayerPanel.tsx` (layers on top, `flex: 1` and scrolling, the selection below) and
  `ui/StylePanel.tsx`. The toolbar's layer button always shows the layer tab (`toggleLayerTab`). `App` makes the `DocumentHistory` and hands it
  to `CadCanvas` and the panel, which reads the layers with `useSyncExternalStore`: **no copy of
  the document in React state or Redux**. The panel only asks (`CadCanvasHandle.addLayer` …) and
  disables what the rules above refuse; its fields are uncontrolled and keyed by the stored value,
  so they commit once (blur, Enter; the colour on the native `change`) and follow undo and remote
  changes. Open/width/tab are in `storedSwitches` (`LayerPanelState`).
- Paper.js layers carry no name: it refuses names of digits only, like `0`.

## Structure

All pure TS and unit-tested unless noted.

- `cad/editor/SelectionEditor.ts`: the editor core, independent of Paper.js and React: the
  selection, a command's object selection and all point prompt machinery (snap, Tab, polar,
  Ortho, OTRACK, Dynamic Input, typed input, LASTPOINT). It gets `EditorPointerEvent`s and key
  events and publishes an immutable `SelectionSnapshot` (prompt, typed input, message, hovered,
  highlighted, grips with the hovered and hot ones, area, cursor mode, snap, Tab position, snap preview, polar track,
  acquired points, object snap track, `from`, `preview`, preview point, Dynamic Input fields,
  can undo/redo) via `subscribe()`. It holds the Tab cycle state and the acquire timer; the
  engines stay stateless. It runs on a `DocumentHistory`; `newTool` creates the tools.
- `cad/editor/tools/`: `EditorTool` (`EditorTool.ts`): the tool sets its `prompt` (`select`, or
  `point` with `input` `point` | `next` (measured from `from`: polar, Ortho, direct distance,
  `@`, DYN dimension) | `vector` | `distance` (from `from` like `next`, but the tool gets
  `distance()`: a typed number as is, or the distance to a point given) | `angle` (likewise
  with the optional `angle()`: typed degrees as they are, or the direction from `from` to a point given, from 0 up to 360;
  with `from` null a `distance` or `angle` prompt takes a number or hands
  the point itself to `point()`, and shows no DYN field), or `keyword`: only an option or
  Enter, given to `text()`; no snap, no DYN field, a click gives nothing, and with its `preview`
  (a `from` and a point) the tool's preview stays as it was there), gets the selected
  objects, points, distances and option text (`''` = Enter or right click), and returns a
  `ToolStep` (`done`, `message`, a `DocumentCommand` to run after the end). A new prompt object
  starts a new point prompt. Previews are `ToolPreview`s (`polyline`, `curve` with a
  `PreviewCurve`, optional `rubberBand` and `curveFor` (what a typed number gives, see Dynamic Input), `direction` for PLINIE's length option, `elements`
  with the `PathSpec`s of changed elements for a grip stretch, `transform` with a matrix for
  the copies of the highlighted elements).
- `cad/editor/commands/`: `DocumentCommand` (`execute`/`undo` on immutable documents, returning
  the new document and the changed element ids), `DocumentHistory` (current document, undo/redo
  stacks, listeners that get a `HistoryChange` (with the document `before` and the `origin`), `revertLast`, `combineLast`, `applyRemote`), `MoveCommand`, `AddLineCommand`,
  `AddPolylineCommand` (its `label` names the command), `AddCircleCommand`, `AddArcCommand`, `AddEllipseCommand`,
  `EraseCommand`, `SubtractCommand` (it removes elements too: with them the vertices no other element uses and groups left empty; `undo` puts the document's arrays back),
  `CompositeCommand`. `CadCanvas` keeps the history of the loaded document; the editor and the
  renderer follow it (`PaperRenderer.updateElements` replaces, adds and removes only the
  changed items as planned by the pure `cad/renderer/sceneUpdate.ts`, subscribed before the
  editor so its overlay sees the new paths). The editor's derived
  structures are rebuilt as a whole on every change for now. `elementEdits.ts`
  (`applyElementEdits`/`revertElementEdits`) applies per-element edits (`ElementEdit`: the element
  afterwards and where its vertices go) and splits shared vertices where elements disagree; new
  edit commands build on it, as `MoveCommand`, `StretchCommand` (grips, label `GRIP_STRETCH`)
  and `TransformCommand` (rotation, scaling or reflection as a `Similarity`, named by its
  `label`: the grip modes and SPIEGELN now, the commands DREHEN and VARIA later) do. `CopyCommand`
  adds copies of elements as such edits would leave them (own vertices, shared where the
  originals share and agree; grouped elements in a copy of their group). `EditCommand` applies
  edits given as a function of the document (a grip's Lengthen and Radius);
  `PolylineVertexCommands.ts` adds or removes a polyline vertex (its `bulges` go along; the
  segments at that vertex become straight) and sets the bulge of a segment (`SetPolylineBulgeCommand`). A label is an `EditorCommand` or a `GripLabel` (`commandNames.ts`, `labelName`).
- `cad/editor/grips/actions.ts` (pure): `gripActions` and what they do (`lengthenEdits`,
  `radiusEdits`, `vertexInsertion`, `vertexRemoval`).
- `cad/editor/grips/stretch.ts`: `stretchTargets` (pure): what each `GripPart` changes when its
  grip goes by a delta, as `ElementEdit`s; null where a grip cannot go. The hot parts of one
  element are taken together (a `move` part takes the element as a whole, an arc goes through
  its three points wherever they are now).
- `cad/editor/tracking/`: `PolarTracking.ts` (`polarAngles`, `nearestRay`, `findPolarTrack`,
  `parseAngleList`/`formatAngleList`), `ObjectSnapTracking.ts` (`toggleAcquired`,
  `trackingAngles`, `findObjectTrack`, `polarWins`), `ortho.ts` (`orthoPoint`); pure and
  stateless, the editor keeps the previous track for the hysteresis.
- `cad/editor/snapping/`: `SnapMode` (modes, German labels, precedence), `SnapGeometry` (exact
  snap primitives per element; snap points of a whole element, so far only GCE, as
  `ElementSnapPoint`), `intersections`, `SnapEngine` (`candidates(query, SnapMemory, previous)`:
  all points in the aperture best first; `find` takes the first). Uses the generic `ShapeIndex`.
- `cad/editor/selection/`: `ElementShapes` (flattened outlines), `ShapeIndex` (`rbush` R-tree
  over their bounds), `picking` (point/window/crossing/lasso), `grips` (`Grip` with its
  `GripTarget`s per element and `GripPart`, `selectionGrips`, `gripAt`), `grouping`. Like the
  snap structures, derived from the document and rebuilt after every change.
- `cad/editor/dynamicInput.ts`: `dynamicLayout` (which fields where), `DynamicInputState`,
  `trackedPointAt` (live values), `dynamicPoint`, `dynamicText` (echo on the command line).
- `cad/renderer/grid.ts` (`gridStep`: adaptive step `spacing × majorEvery^k`, `gridLines`: only
  the visible lines; `parseGridSpacing`, `parseMajorEvery`), `cad/renderer/ucsIcon.ts`
  (`ucsIconExtent`, `ucsIconPosition`).
- **Polyline arcs:** a polyline has a `bulges` entry per vertex for the segment that starts
  there (DXF bulge: tan of a quarter of the arc's angle, 0 straight, positive counter-clockwise).
  `cad/geometry/polyline.ts` is the one place that reads them (`polylineSegments`, `bulgeArc`,
  `bulgeThrough`, `segmentMidpoint`, `segmentEndDirection`); `PathSpec.polylinePathSpec` draws
  them, `SnapGeometry` gives a bulged segment as its `arc` primitive, so picking and snapping
  need nothing of their own. Code that builds or changes a polyline must keep `bulges` as long
  as `vertexIds`.
- `cad/geometry/`: `bezier`, `intersect`, `arc.angleOnArc`, `arc.arcThrough`, `arc.arcEndToward`, `arc.arcCenterOverChord`, `polygon.polygonCentroid`,
  `regionBoolean` (`subtractShapes` and `unionShapes` on `ClosedShape`s, outlines of segments and circular arcs or circles: edges cut where they meet, each piece kept if exactly one of its sides is in the result, joined to loops; `closedShapeArea`),
  `ellipse` (rotated ellipses), `circle`, `similarity` (`rotationAbout`, `scalingAbout`,
  `reflectionAcross`; quarter turns exact). `cad/model/drawOrder.ts` gives the renderer's element
  order for selection and snapping.
- `cad/editor/overlays/SelectionOverlay.ts` (Paper.js): hover/selection highlights as restyled
  copies of the rendered paths, grips coloured by state (beziers also get a dashed control frame), rectangle/
  lasso, the move preview (offset copies, originals dimmed by `PaperRenderer.setDimmed`; the
  same copies under a matrix for a `transform` preview), the
  preview of a grip stretch (the changed elements built from their `PathSpec`), the
  tool previews (`PathSpec.ellipsePathSpec`, closed path for a polygon), one palette per theme.
  Its parts are groups: selection highlights, move copies and grips are rebuilt only when the
  selection, the rendered paths (`OverlayHost.revision`), the theme or the zoom change; a move
  shifts the group of its copies.
- `ui/canvasInput.ts`: the single owner of canvas input (zoom, pan, forwarding to the editor,
  pointer capture, lost-release and `pointercancel` handling, Shift state via
  `InputTarget.setShiftHeld`) and of the cursor. `ui/CommandLine.tsx` is display only.
- `ui/SnapMarker.ts`: SVG/DOM layer over the canvas, positioned by `CadCanvas` in view px: snap
  marker, tooltip (flips at the canvas edge), tracking paths (`showTracking`), acquired points,
  rubber band (above the tracking paths), snap point preview, base point cross. `CadCanvas` also
  draws the Dynamic Input panel or dimension. `ui/StatusBar.tsx`: RASTER, ORTHO, POLAR, OFANG,
  OTRACK and DYN switches on the left, position and zoom on the right (so the switches never
  move).
- `ui/GripMenu.ts`: DOM menu of a grip's actions at the grip, flipped at the canvas edge;
  unlike the other layers it takes the pointer and reports the action clicked.
- `ui/CrosshairCursor.ts`: the system pointer is hidden over the canvas; an AutoCAD-like
  crosshair as a DOM layer moved by CSS transform (the drawing is never redrawn for it), pick
  box in its centre, a minus sign while Shift is held; the grab hand while panning.

## Collaboration

`src/collaboration/` (`docs/architecture/collaboration.md` has the whole picture). After the plan
is shown, `useCollaboration` loads `GET /api/plans/{id}/collaboration` (`CadApiClient`:
`loadCollaborationAccess`) and `createCollaboration` connects to the namespace it names (the
tenant) with the signed token: the server puts the socket in the room of the plan's project. It is
shaped like a store (`getState`/`subscribe`), `connect` is injectable for tests, and a reconnect
asks for a fresh token (the first lives only long enough for one handshake). Only the first answer
decides between `connected` and `full`; any other trouble is `offline` and never stops the editor.
`ui/CollaborationStatus.tsx` shows it in the toolbar. `src/collaboration/types.ts` repeats the
server's message shapes by hand (no codegen). Vite proxies `/socket.io` to the `collaboration`
service (`COLLAB_PROXY_TARGET` when running on the host). **Pointers:** `CadCanvas` tells the room where
its crosshair shows (`shareCursor`, in model coordinates, snap point included, nothing while the crosshair
is hidden) and draws the others' (`ui/RemoteCursors.ts`: a dashed cross and the name, one of the five
`--collab-color-*` tokens by `Collaborator.color`; sizes are constants there). They travel in the
`CursorChannel` of the `Collaboration` (`useCollaboration` returns it as `cursors`), not in
`CollaborationState`, so they never render React; `createCollaboration` throttles them
(`CURSOR_INTERVAL_MS`), sends only while somebody else is in the room and `volatile` (details in
`docs/architecture/collaboration.md`). **Selections:** what another collaborator shows as selected
(`SelectionSnapshot.highlighted`, sent by `shareSelection` over the `SelectionChannel`; `useCollaboration`
returns both channels as `presence`) is locked here. It is editor state by element id, never a field of
the element or the document: `SelectionEditor.setSelectedByOthers` keeps those elements out of every pick
(`pickAt`'s `accept`, `free`) and out of the own selection and reports `blocked` while the cursor is on one
(`CrosshairCursor.setBlocked`), `PaperRenderer.setSelectedByOthers` draws them faintly
(`SELECTED_BY_OTHERS_OPACITY`), `ui/RemoteSelections.ts` puts the name over each (`selectionLabels`, pure).
While something is selected here the pointer is not sent. An element two picked at once stays with the
smaller collaborator id (`createCollaboration`: `refreshSelections`). **Changes:** every change of the
`DocumentHistory` made here (a command, undo, redo, `revertLast`) goes to the others as a `DocumentPatch`
(`commands/DocumentPatch.ts`, pure: `diffDocuments`, `applyDocumentPatch`), never as the command object;
`CadCanvas` is the one place that sends and applies (`ChangeChannel`). A received one comes in through
`DocumentHistory.applyRemote`: no undo step, and its `HistoryChange.origin` is the collaborator id (null
for what was done here), which is how a history listener tells the two apart. **A new command needs
nothing for this** as long as it changes only vertices, elements, groups, layers and styles; one that
changes floors needs them in the patch. A patch that does not fit (another plan, an element left without a
vertex) is left out with a console warning; what can still drift apart is in `docs/architecture/collaboration.md`.

## Saving

`cad/persistence/PlanSaver.ts` (`createPlanSaver`, pure, a store like `createCollaboration` with
injectable timers; `ui/usePlanSaver.ts` makes one per loaded plan, none for a `?stress=` plan) subscribes
to the `DocumentHistory` and queues the `diffDocuments` patch of every change made here (`origin`
null: commands, undo, redo, `revertLast`); received changes are their author's to save. After
`SAVE_DELAY_MS` it sends everything queued as one `CadApiClient.savePlanChanges` (`PATCH
/api/plans/{id}/document`, `toSavedPatch`), one request at a time, the order kept. A failed connection
or a 5xx is tried again after `SAVE_RETRY_MIN_MS`, doubling up to `SAVE_RETRY_MAX_MS`; a 4xx (409: the
patch does not fit the stored plan) is a `conflict`, after which nothing is sent until the page is
reloaded. `ui/SaveStatus.tsx` shows the `SaveState` in the toolbar (tokens `--save-*` in
`index.css`), with a reload button at a conflict; `usePlanSaver` holds up leaving the page while
something is open (not at a conflict). **A new command needs nothing for this**, like for the
collaboration: what is in a `DocumentPatch` is saved. The backend side is in
`docs/architecture/plan-persistence.md`, "Saving".

## Settings

`src/settings/editorSettings.ts` (`EditorSettings`, `DEFAULT_EDITOR_SETTINGS`) holds the
AutoCAD-like system variables (`crosshairSize` ~ CURSORSIZE, `pickboxSize` ~ PICKBOX and the
hover/click tolerance, `apertureSize` ~ APERTURE, `showApertureBox` ~ APBOX, `snapMarkerSize`
~ AUTOSNAPSIZE, `snapMarker`/`snapTooltip`/`snapMagnet` ~ AUTOSNAP, `polarTolerance` (also for
OTRACK), `trackingAcquireDelay`, `snapPreview`, `previewColor`, `gridColor` and `gridAxisColor` per theme,
`gripSize` ~ GRIPSIZE, `gripColor` ~ GRIPCOLOR/GRIPHOVER/GRIPHOT, `gripMenu` ~
GRIPMULTIFUNCTIONAL, `gripMenuDelay`, `gripObjectLimit` ~ GRIPOBJLIMIT,
`gridMinSpacing`, `ucsIcon…` ~ UCSICON, `compassSize`/`compassOpacity` ~ the ViewCube,
`layerPanelWidth`/`layerPanelMinWidth`/`layerPanelMaxWidth`). Code receives the object (App → `CadCanvas` → editor
and crosshair) rather than importing the defaults, so the user can change them later; for now
they are read when a document is loaded. The switches live in App state and may change at any
time: `SnapSettings` (F3, OSMODE), `TrackingModes` (Ortho F8, `PolarSettings` F10),
`ObjectTrackingSettings` (F11), `DynamicInputSettings` (F12), `GridSettings` (F7). They are
remembered per browser (`settings/storedSwitches.ts`: `localStorage`, every value validated and
falling back to its default; also whether the layer panel is open and how wide), like the theme, the language and the method a `ToolFlyout` used
last; a new switch or value needs its line in `parseSwitches`.

## Look (theme.css)

The chrome (toolbar, tool rail, status bar, command line, side panel, menus) is styled by
`src/theme.css`, imported last in `main.tsx` so it wins over `index.css` and `App.css`; `App.css`
keeps the structure (display, positioning) and the canvas layers, `index.css` the overlay and
drawing tokens. `.app` is a grid (rail, header and status bar heights there); the command line floats
over the drawing, centred by `--side-panel-width`, which `App` sets on `.app`. Its tokens (`--chrome*`,
`--line*`, `--ink*`, `--signal*` for "on", `--focus-ring` for focus and selection) map the older
names (`--text`, `--surface`, `--border` …) in light mode; in dark mode those come from `index.css`.
Icons are SVGs in the JSX (`ui/UiIcon.tsx` for the toolbar and status bar, `ToolIcon`, `PanelIcon`),
no masks or glyphs, apart from the brand mark. Fonts: Barlow and IBM Plex Mono, self-hosted from the
`@fontsource` packages (imported in `main.tsx`, only the weights used), never from a third-party CDN.

## Translations, theme

- German and English with i18next (`src/i18n/i18n.ts`, one instance, also used outside React:
  `t` in the editor core and the DOM layers). Texts in `src/i18n/locales/de.ts` (the reference;
  its type `Translations` types the keys) and `en.ts` (typed as `Translations`, so a missing
  key fails `tsc`); command line texts follow the German resp. English AutoCAD. **Never
  hard-code visible text.** `SelectionEditor` keeps messages as thunks and translates them when
  it builds a snapshot; `CadCanvas` calls `refreshTexts()` on `languageChanged`. Command names
  are not in the translation files: `cad/editor/commandAliases.json` maps each English AutoCAD
  name (the command id, `EditorCommand`) to its aliases, the first being the German name
  (`commandNames.ts`: `commandName`, `findCommand`; a name wins over an alias); prompts take it
  as `{{command}}`. Tests run in German (`src/i18n/testSetup.ts`).
- Light/dark mode: `ui/theme.ts` (`system`/`light`/`dark`; only a choice made in the toolbar is stored, until then `defaultTheme()` applies (`src/defaultTheme.ts`: `data-default-theme` from `EDITOR_THEME`, else `VITE_THEME`, else the setting `theme`; `null` = system); `data-theme` on `<html>` for the CSS
  tokens in `index.css`). Drawing colours are adapted for display only in
  `cad/renderer/displayColor.ts`; the stored document is never changed. `DARK_CANVAS_BG` there
  must match `--canvas-bg` in `index.css`. Overlay colours are tokens (`--crosshair`,
  `--snap-marker`, `--polar-track`, `--preview-color`, `--dyn-*`, `--ucs-icon` …).
