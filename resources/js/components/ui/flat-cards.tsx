/*
 * Settings pages are written on the page, not in boxes: put FLAT_CARDS on a wrapper and every
 * <Card> inside loses its border, shadow and side padding, with a hairline between two cards that
 * follow each other. The cards keep their markup (and their tests); only the look changes.
 * Reads the `data-slot` attributes of components/ui/card.tsx.
 */
export const FLAT_CARDS = [
    '[&_[data-slot=card]]:rounded-none [&_[data-slot=card]]:border-0 [&_[data-slot=card]]:bg-transparent [&_[data-slot=card]]:shadow-none',
    '[&_[data-slot=card]+[data-slot=card]]:border-t [&_[data-slot=card]+[data-slot=card]]:pt-8',
    '[&_[data-slot=card-header]]:px-0 [&_[data-slot=card-header]]:pb-5 [&_[data-slot=card-header]]:pt-0',
    '[&_[data-slot=card-content]]:px-0 [&_[data-slot=card-content]]:pb-0',
    '[&_[data-slot=card-footer]]:px-0 [&_[data-slot=card-footer]]:pb-0',
    '[&_[data-slot=card-title]]:text-lg',
].join(' ');
