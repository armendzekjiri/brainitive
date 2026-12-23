import { Head, Link } from '@inertiajs/react';
import { ArrowRight, Check, Wrench } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { TONED, tint, tone } from '@/components/tone';
import { TOOLS, TOOLS_COLOR } from '@/components/tools/catalog';
import { cn } from '@/lib/utils';

/** Tools (v1.56.0): small helpers that belong to you, not to a workspace. One card per entry of `TOOLS`. */
export default function ToolsIndex() {
    return (
        <AppLayout>
            <Head title="Tools" />
            <div className="min-h-full bg-card px-6 pb-16 pt-10 md:px-10 xl:px-14">
                <div className="flex min-w-0 items-start gap-4">
                    <span className="flex size-12 shrink-0 items-center justify-center rounded-xl" style={{ background: tint(TOOLS_COLOR, 16), color: TOOLS_COLOR }} aria-hidden="true">
                        <Wrench className="size-6" />
                    </span>
                    <div className="min-w-0">
                        <h1 className="text-[28px] font-semibold leading-tight tracking-tight">Tools</h1>
                        <p className="mt-1 text-sm text-muted-foreground">Small helpers for everyday work. They are yours: what you do here belongs to no workspace or project.</p>
                    </div>
                </div>

                <ul className="mt-8 grid gap-4 sm:grid-cols-2 xl:grid-cols-3" aria-label="Tools">
                    {TOOLS.map((tool) => (
                        <li key={tool.key}>
                            <Link href={route(tool.routeName)} className={cn(TONED, 'group flex h-full flex-col rounded-xl p-5')} style={tone(tool.color)}>
                                <span className="flex items-center gap-3">
                                    <span className="flex size-10 shrink-0 items-center justify-center rounded-lg" style={{ background: tint(tool.color, 18), color: tool.color }} aria-hidden="true">
                                        <tool.icon className="size-5" />
                                    </span>
                                    <span className="text-base font-semibold tracking-tight">{tool.name}</span>
                                    <ArrowRight className="ml-auto size-4 text-muted-foreground transition-transform group-hover:translate-x-0.5" aria-hidden="true" />
                                </span>
                                <span className="mt-3 block text-sm text-foreground/85">{tool.description}</span>
                                <span className="mt-3 block space-y-1">
                                    {tool.points.map((point) => (
                                        <span key={point} className="flex items-start gap-1.5 text-[13px] text-muted-foreground">
                                            <Check className="mt-0.5 size-3.5 shrink-0" style={{ color: tool.color }} aria-hidden="true" />
                                            {point}
                                        </span>
                                    ))}
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
                <p className="mt-6 text-sm text-muted-foreground">More tools will follow.</p>
            </div>
        </AppLayout>
    );
}
