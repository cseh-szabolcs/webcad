/** Paths in a 24×24 box, stroked in the text colour (`.ui-icon` in theme.css). */
const PATHS = {
    undo: 'M9 14 4 9l5-5 M4 9h10.5a5.5 5.5 0 0 1 0 11H11',
    redo: 'm15 14 5-5-5-5 M20 9H9.5a5.5 5.5 0 0 0 0 11H13',
    // Corners around a square: everything in view
    fit: 'M3 8V3h5M16 3h5v5M21 16v5h-5M8 21H3v-5 M9 8h6a1 1 0 0 1 1 1v6a1 1 0 0 1-1 1H9a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1z',
    chevron: 'm6 9 6 6 6-6',
} as const;

export type UiIconName = keyof typeof PATHS;

/** Icon of the toolbar and status bar buttons; decorative, the button carries the name. */
export function UiIcon({ name, size }: { name: UiIconName; size: number }) {
    return (
        <svg className={`ui-icon ui-icon-${name}`} width={size} height={size} viewBox="0 0 24 24" aria-hidden="true">
            <path d={PATHS[name]} />
        </svg>
    );
}
