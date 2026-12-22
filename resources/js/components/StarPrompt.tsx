import { formatStars, GitHubMark, useGitHubRepo } from '@/components/GitHubStarButton';
import type { PageProps } from '@/types';
import { usePage } from '@inertiajs/react';
import axios from 'axios';
import { Star, X } from 'lucide-react';
import { useState } from 'react';

/**
 * "Enjoying Brainitive? Star us on GitHub" — a small card at the bottom of the sidebar, not a
 * dialog: it never blocks work. The server shows it once, after a week of use (`starPrompt`,
 * GithubStars::promptFor); closing it or following the link hides it for good.
 */
export function StarPrompt() {
    const show = usePage<PageProps>().props.starPrompt === true;
    const { url, stars } = useGitHubRepo();
    const [closed, setClosed] = useState(false);
    if (!show || closed) return null;

    const dismiss = () => {
        setClosed(true);
        // not saved (offline)? it shows again on the next visit, which is fine
        void axios.post(route('onboarding.star-prompt-dismissed')).catch(() => {});
    };

    return (
        <section aria-label="Star Brainitive on GitHub" className="relative mb-3 rounded-lg border border-sidebar-border bg-card p-3 text-[13px] shadow-[0_1px_0_rgba(15,23,42,0.04)]">
            <button
                type="button"
                onClick={dismiss}
                aria-label="Not now"
                title="Not now"
                className="absolute right-1.5 top-1.5 grid size-6 place-items-center rounded text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            >
                <X className="size-3.5" />
            </button>
            <p className="pr-6 font-semibold text-foreground">Enjoying Brainitive?</p>
            <p className="mt-0.5 leading-snug text-muted-foreground">
                A star on GitHub really helps us: other teams find Brainitive through it, and every star motivates us to keep building.
            </p>
            <a
                href={url}
                target="_blank"
                rel="noopener"
                onClick={dismiss}
                className="mt-2.5 inline-flex h-8 w-full items-center justify-center gap-1.5 rounded-md border border-border bg-card px-3 font-medium text-foreground transition-colors hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            >
                <GitHubMark className="size-3.5" />
                Star on GitHub
                {stars !== null && (
                    <span className="inline-flex items-center gap-0.5 tabular-nums text-muted-foreground">
                        <Star className="size-3 fill-current" aria-hidden />
                        {formatStars(stars)}
                    </span>
                )}
            </a>
        </section>
    );
}
