import { useCallback, useEffect, useId, useState } from 'react';
import { Dices, RefreshCw } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { DEFAULT_PASSWORD_OPTIONS, PASSWORD_MAX_LENGTH, PASSWORD_MIN_LENGTH, generatePassword, type PasswordOptions } from '@/lib/secrets/password';

const CLASSES: { key: 'upper' | 'lower' | 'digits' | 'symbols'; label: string }[] = [
    { key: 'upper', label: 'Upper case (A–Z)' },
    { key: 'lower', label: 'Lower case (a–z)' },
    { key: 'digits', label: 'Digits (0–9)' },
    { key: 'symbols', label: 'Symbols (!#$…)' },
];

/**
 * "Generate password" next to the secret field (Tools, v1.56.0). Everything happens in this browser
 * (lib/secrets/password.ts, crypto.getRandomValues): a password is only ever sent, encrypted, when the person
 * creates a link with it.
 */
export function PasswordGenerator({ onUse, disabled = false }: { onUse: (password: string) => void; disabled?: boolean }) {
    const [open, setOpen] = useState(false);
    const [options, setOptions] = useState<PasswordOptions>(DEFAULT_PASSWORD_OPTIONS);
    const [password, setPassword] = useState('');
    const id = useId();

    const roll = useCallback(() => setPassword(generatePassword(options)), [options]);
    // a new one whenever the panel opens or a setting changes; nothing is generated while it is closed
    useEffect(() => {
        if (open) roll();
        else setPassword('');
    }, [open, roll]);

    const chosen = CLASSES.filter((entry) => options[entry.key]).length;

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <Button type="button" variant="outline" size="sm" className="h-8 gap-1.5" disabled={disabled}>
                    <Dices className="size-3.5" />
                    Generate password
                </Button>
            </PopoverTrigger>
            <PopoverContent align="end" className="w-80 space-y-4">
                <div>
                    <p className="text-sm font-medium">Password generator</p>
                    <p className="mt-0.5 text-xs text-muted-foreground">Made in your browser. Nothing is sent until you create a link.</p>
                </div>

                <div className="flex items-center gap-2">
                    <output aria-label="Generated password" className="min-w-0 flex-1 break-all rounded-md border border-input bg-muted/40 px-2.5 py-2 font-mono text-[13px] leading-snug">
                        {password}
                    </output>
                    <Button type="button" variant="ghost" size="icon" className="size-8 shrink-0" onClick={roll} aria-label="Another password">
                        <RefreshCw className="size-4" />
                    </Button>
                </div>

                <div>
                    <div className="flex items-center justify-between">
                        <label htmlFor={`${id}-length`} className="text-sm font-medium">Length</label>
                        <span className="text-sm tabular-nums text-muted-foreground">{options.length} characters</span>
                    </div>
                    <input
                        id={`${id}-length`}
                        type="range"
                        min={PASSWORD_MIN_LENGTH}
                        max={PASSWORD_MAX_LENGTH}
                        step={1}
                        value={options.length}
                        onChange={(event) => setOptions((current) => ({ ...current, length: Number(event.target.value) }))}
                        className="mt-2 w-full accent-primary"
                    />
                </div>

                <fieldset className="space-y-1.5">
                    <legend className="mb-1.5 text-sm font-medium">Characters</legend>
                    {CLASSES.map((entry) => (
                        <label key={entry.key} className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                className="size-4 rounded border-input accent-primary"
                                checked={options[entry.key]}
                                // the last class stays on: a password needs characters
                                disabled={options[entry.key] && chosen === 1}
                                onChange={(event) => setOptions((current) => ({ ...current, [entry.key]: event.target.checked }))}
                            />
                            {entry.label}
                        </label>
                    ))}
                    <label className="flex items-center gap-2 pt-1.5 text-sm">
                        <input
                            type="checkbox"
                            className="size-4 rounded border-input accent-primary"
                            checked={options.avoidLookAlikes}
                            onChange={(event) => setOptions((current) => ({ ...current, avoidLookAlikes: event.target.checked }))}
                        />
                        Avoid look-alikes (l, 1, I, O, 0 …)
                    </label>
                </fieldset>

                <Button
                    type="button"
                    size="sm"
                    className="w-full"
                    disabled={password === ''}
                    onClick={() => {
                        onUse(password);
                        setOpen(false);
                    }}
                >
                    Use this password
                </Button>
            </PopoverContent>
        </Popover>
    );
}
