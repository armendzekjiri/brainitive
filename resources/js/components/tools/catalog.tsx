import { KeyRound, type LucideIcon } from 'lucide-react';

/*
 * Tools (v1.56.0): the list of tools as data. The Tools page renders one card per entry; a new tool is one more
 * entry here plus its own page and routes. This file is .tsx on purpose: Tailwind only scans .tsx files.
 */

export interface ToolEntry {
    key: string;
    name: string;
    /** One sentence on the card. */
    description: string;
    /** Short facts under the description. */
    points: string[];
    /** Ziggy route name of the tool's page. */
    routeName: string;
    icon: LucideIcon;
    color: string;
}

export const TOOLS_COLOR = '#7C3AED';

export const TOOLS: ToolEntry[] = [
    {
        key: 'secrets',
        name: 'One-time secret',
        description: 'Send a password, a key or a file through a link that destroys itself.',
        points: ['Encrypted in your browser: the server cannot read it', 'Expires, and opens only as often as you allow', 'Optional passphrase or a code by email'],
        routeName: 'tools.secrets.index',
        icon: KeyRound,
        color: '#7C3AED',
    },
];
