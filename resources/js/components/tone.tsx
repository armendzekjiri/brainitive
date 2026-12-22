import type { CSSProperties } from 'react';

/*
 * Colour on the white pages (workspace home, project page): a thing's own colour (project colour,
 * kind of content) as a light fill with a hairline in the same colour, instead of grey boxes.
 * Works in light and dark: the colour is mixed into whatever is behind it.
 *
 * This file is .tsx on purpose: Tailwind only scans .tsx files for class names (tailwind.config.js).
 */

/** `color` at `percent` strength over whatever is behind it. */
export const tint = (color: string, percent: number) => `color-mix(in srgb, ${color} ${percent}%, transparent)`;

/** Sets the `--tone` colour that `TONED` reads. */
export const tone = (color: string) => ({ '--tone': color }) as CSSProperties;

/** A card / pill in its `--tone` colour: light fill, hairline in the same colour, stronger on hover. */
export const TONED =
    'border border-[color-mix(in_srgb,var(--tone)_18%,transparent)] bg-[color-mix(in_srgb,var(--tone)_6%,transparent)] transition-colors hover:bg-[color-mix(in_srgb,var(--tone)_12%,transparent)]';
