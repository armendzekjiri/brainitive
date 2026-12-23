import { FormEvent, useEffect, useId, useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import axios from 'axios';
import { AtSign, ChevronLeft, Copy, Eye, EyeOff, KeyRound, Lock, Paperclip, Plus, ShieldCheck, Trash2, TriangleAlert, X } from 'lucide-react';
import { toast } from 'sonner';
import AppLayout from '@/Layouts/AppLayout';
import {
    AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { tint } from '@/components/tone';
import { TOOLS_COLOR } from '@/components/tools/catalog';
import { PasswordGenerator } from '@/components/tools/PasswordGenerator';
import { QrCode } from '@/components/tools/QrCode';
import { EXPIRY_LABELS, SecretStateChip, copyText, formatBytes, formatMoment, times } from '@/components/tools/shared';
import { cryptoAvailable, encryptSecret } from '@/lib/secrets/crypto';
import type { PageProps, ToolSecretLink } from '@/types';

interface Props extends PageProps {
    links: ToolSecretLink[];
    limits: { textChars: number; fileKb: number; maxOpens: number; keepDays: number };
    expiryOptions: string[];
    defaultExpiry: string;
}

/** The link as it exists only in this browser, right after creating it. */
interface Created {
    uuid: string;
    url: string;
    expiresAt: string | null;
    maxOpens: number;
    passphrase: boolean;
    recipient: string | null;
}

type FieldErrors = Partial<Record<'payload' | 'file' | 'limit' | 'recipient_email' | 'max_opens' | 'expires_in' | 'label', string>>;

const SECTION_LABEL = 'text-xs font-semibold uppercase tracking-wide text-muted-foreground';
const HINT = 'mt-1.5 text-[13px] text-muted-foreground';
const ERROR = 'mt-1.5 text-[13px] text-destructive';

/**
 * Tools → one-time secret (v1.56.0): share a text or a file through a link that destroys itself. The browser
 * encrypts (lib/secrets/crypto.ts); the server gets ciphertext only, and the link with its key exists only here.
 */
export default function ToolSecrets({ links, limits, expiryOptions, defaultExpiry }: Props) {
    const id = useId();
    const [supported, setSupported] = useState(true);
    useEffect(() => setSupported(cryptoAvailable()), []);

    const [text, setText] = useState('');
    const [file, setFile] = useState<File | null>(null);
    const [passphrase, setPassphrase] = useState('');
    const [showPassphrase, setShowPassphrase] = useState(false);
    const [expiresIn, setExpiresIn] = useState(defaultExpiry);
    const [maxOpens, setMaxOpens] = useState('1');
    const [recipient, setRecipient] = useState('');
    const [label, setLabel] = useState('');
    const [notify, setNotify] = useState(false);
    const [errors, setErrors] = useState<FieldErrors>({});
    /** What the button says while it works; null = idle. */
    const [busy, setBusy] = useState<string | null>(null);
    const [created, setCreated] = useState<Created | null>(null);
    const [deleting, setDeleting] = useState<ToolSecretLink | null>(null);
    const fileInput = useRef<HTMLInputElement>(null);
    const fileLimit = limits.fileKb * 1024;

    const clearForm = () => {
        setText('');
        setFile(null);
        setPassphrase('');
        setShowPassphrase(false);
        setRecipient('');
        setLabel('');
        setNotify(false);
        setErrors({});
        if (fileInput.current) fileInput.current.value = '';
    };

    const pickFile = (picked: File | null) => {
        if (picked && picked.size > fileLimit) {
            setErrors((current) => ({ ...current, file: `“${picked.name}” is larger than ${formatBytes(fileLimit)}.` }));
            if (fileInput.current) fileInput.current.value = '';
            return;
        }
        setErrors((current) => ({ ...current, file: undefined, payload: undefined }));
        setFile(picked);
    };

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        if (busy !== null || !supported) return;

        const problems: FieldErrors = {};
        if (text.trim() === '' && !file) problems.payload = 'Enter a text or choose a file.';
        if (text.length > limits.textChars) problems.payload = `The text is longer than ${limits.textChars.toLocaleString()} characters.`;
        if (file && file.size > fileLimit) problems.file = `“${file.name}” is larger than ${formatBytes(fileLimit)}.`;
        setErrors(problems);
        if (Object.keys(problems).length > 0) return;

        setBusy('Encrypting…');
        try {
            const encrypted = await encryptSecret({
                text,
                file: file ? { name: file.name, type: file.type, bytes: new Uint8Array(await file.arrayBuffer()) } : null,
                passphrase: passphrase === '' ? null : passphrase,
            });

            // only ciphertext and settings leave the browser; `encrypted.key` stays here
            const form = new FormData();
            form.append('payload', encrypted.payload);
            form.append('salt', encrypted.salt);
            form.append('access', encrypted.access);
            if (encrypted.proof !== null && encrypted.iterations !== null) {
                form.append('proof', encrypted.proof);
                form.append('kdf_iterations', String(encrypted.iterations));
            }
            form.append('expires_in', expiresIn);
            form.append('max_opens', maxOpens);
            form.append('notify', notify ? '1' : '0');
            if (recipient.trim() !== '') form.append('recipient_email', recipient.trim());
            if (label.trim() !== '') form.append('label', label.trim());
            if (encrypted.file) form.append('file', new Blob([encrypted.file], { type: 'application/octet-stream' }), 'secret.bin');

            setBusy('Saving…');
            const { data } = await axios.post<{ url: string; link: ToolSecretLink }>(route('tools.secrets.store'), form);

            setCreated({
                uuid: data.link.uuid,
                url: `${data.url}#${encrypted.key}`,
                expiresAt: data.link.expires_at,
                maxOpens: data.link.max_opens,
                passphrase: data.link.has_passphrase,
                recipient: data.link.recipient,
            });
            clearForm();
            router.reload({ only: ['links'] });
        } catch (error) {
            const status = axios.isAxiosError(error) ? error.response?.status : undefined;
            if (status === 422) {
                const sent = (axios.isAxiosError(error) ? (error.response?.data as { errors?: Record<string, string[]> } | undefined)?.errors : undefined) ?? {};
                const known: FieldErrors = {};
                for (const [field, messages] of Object.entries(sent)) {
                    const key = (['payload', 'file', 'limit', 'recipient_email', 'max_opens', 'expires_in', 'label'] as const).find((name) => name === field) ?? 'limit';
                    known[key] ??= messages[0];
                }
                setErrors(known);
                toast.error(Object.values(known)[0] ?? 'The link could not be created.');
            } else if (status === 413) {
                setErrors({ file: 'The file is too large for this server.' });
                toast.error('The file is too large for this server.');
            } else if (status === 429) {
                toast.error('Too many links in a short time. Try again in a minute.');
            } else if (status === 419) {
                toast.error('This page is out of date. Reload it and try again.');
            } else {
                toast.error('The link could not be created. Nothing was saved.');
            }
        } finally {
            setBusy(null);
        }
    };

    const deleteLink = () => {
        if (!deleting) return;
        const uuid = deleting.uuid;
        router.delete(route('tools.secrets.destroy', uuid), {
            preserveScroll: true,
            onSuccess: () => {
                toast.success('Deleted. Nobody can open this link any more.');
                // the link still on show above is this one: it is dead now, do not keep offering it
                setCreated((current) => (current?.uuid === uuid ? null : current));
            },
            onError: () => toast.error('The link could not be deleted.'),
            onFinish: () => setDeleting(null),
        });
    };

    return (
        <AppLayout>
            <Head title="One-time secret" />
            <div className="min-h-full bg-card px-6 pb-16 pt-8 md:px-10 xl:px-14">
                <Link href={route('tools.index')} className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground">
                    <ChevronLeft className="size-4" />
                    Tools
                </Link>
                <div className="mt-3 flex min-w-0 items-start gap-4">
                    <span className="flex size-12 shrink-0 items-center justify-center rounded-xl" style={{ background: tint(TOOLS_COLOR, 16), color: TOOLS_COLOR }} aria-hidden="true">
                        <KeyRound className="size-6" />
                    </span>
                    <div className="min-w-0">
                        <h1 className="text-[28px] font-semibold leading-tight tracking-tight">One-time secret</h1>
                        <p className="mt-1 max-w-2xl text-sm text-muted-foreground">
                            Send a password, a key or a file through a link that destroys itself. It is encrypted in your browser before it is sent: this server stores
                            something it cannot read.
                        </p>
                    </div>
                </div>

                <div className="mt-8 grid gap-x-12 gap-y-10 xl:grid-cols-[minmax(0,640px)_minmax(0,1fr)]">
                    <section aria-label={created ? 'Your link' : 'New secret link'} className="min-w-0">
                        {created ? (
                            <CreatedLink created={created} onAnother={() => setCreated(null)} />
                        ) : !supported ? (
                            <div className="rounded-lg border border-border bg-muted/40 px-4 py-4" role="alert">
                                <p className="flex items-center gap-2 text-sm font-medium">
                                    <TriangleAlert className="size-4 text-amber-600" />
                                    This browser cannot encrypt on this page
                                </p>
                                <p className="mt-1.5 text-sm text-muted-foreground">
                                    Encryption in the browser needs a secure connection (https, or localhost) and a current browser. Nothing can be shared from here, and
                                    nothing was sent. Open Brainitive over https and try again.
                                </p>
                            </div>
                        ) : (
                            <form onSubmit={submit} className="space-y-6" noValidate>
                                {errors.limit && (
                                    <p className="rounded-lg border border-destructive/40 bg-destructive/5 px-4 py-3 text-sm text-destructive" role="alert">{errors.limit}</p>
                                )}

                                <div>
                                    <div className="flex flex-wrap items-end justify-between gap-2">
                                        <Label htmlFor={`${id}-text`}>Secret</Label>
                                        <PasswordGenerator onUse={(password) => { setText(password); setErrors((current) => ({ ...current, payload: undefined })); }} disabled={busy !== null} />
                                    </div>
                                    <Textarea
                                        id={`${id}-text`}
                                        value={text}
                                        onChange={(event) => {
                                            setText(event.target.value);
                                            if (errors.payload) setErrors((current) => ({ ...current, payload: undefined }));
                                        }}
                                        rows={5}
                                        maxLength={limits.textChars}
                                        spellCheck={false}
                                        autoComplete="off"
                                        placeholder="A password, an API key, a note…"
                                        className="mt-2 font-mono text-[13px]"
                                        aria-invalid={!!errors.payload}
                                        aria-describedby={`${id}-text-hint`}
                                    />
                                    <p id={`${id}-text-hint`} className={errors.payload ? ERROR : HINT} role={errors.payload ? 'alert' : undefined}>
                                        {errors.payload ?? `${text.length.toLocaleString()} of ${limits.textChars.toLocaleString()} characters`}
                                    </p>
                                </div>

                                <div>
                                    <Label htmlFor={`${id}-file`}>File <span className="font-normal text-muted-foreground">(optional)</span></Label>
                                    {/* out of the tab order: the button below (and the label) open it */}
                                    <input id={`${id}-file`} ref={fileInput} type="file" tabIndex={-1} disabled={busy !== null} className="sr-only" onChange={(event) => pickFile(event.target.files?.[0] ?? null)} data-testid="secret-file" />
                                    {file ? (
                                        <div className="mt-2 flex items-center gap-2 rounded-md border border-input px-3 py-2 text-sm">
                                            <Paperclip className="size-4 shrink-0 text-muted-foreground" />
                                            <span className="min-w-0 flex-1 truncate">{file.name}</span>
                                            <span className="shrink-0 text-muted-foreground">{formatBytes(file.size)}</span>
                                            <button type="button" aria-label="Remove the file" className="rounded p-0.5 text-muted-foreground hover:bg-muted hover:text-foreground" onClick={() => { setFile(null); setErrors((current) => ({ ...current, file: undefined })); if (fileInput.current) fileInput.current.value = ''; }}>
                                                <X className="size-4" />
                                            </button>
                                        </div>
                                    ) : (
                                        <div className="mt-2">
                                            <Button type="button" variant="outline" size="sm" className="h-8 gap-1.5" onClick={() => fileInput.current?.click()} disabled={busy !== null}>
                                                <Paperclip className="size-3.5" />
                                                Choose a file
                                            </Button>
                                        </div>
                                    )}
                                    <p className={errors.file ? ERROR : HINT} role={errors.file ? 'alert' : undefined}>
                                        {errors.file ?? `One file, up to ${formatBytes(fileLimit)}. Its name and type are encrypted too.`}
                                    </p>
                                </div>

                                <div>
                                    <Label htmlFor={`${id}-passphrase`}>Passphrase <span className="font-normal text-muted-foreground">(optional)</span></Label>
                                    <div className="relative mt-2">
                                        <Input
                                            id={`${id}-passphrase`}
                                            type={showPassphrase ? 'text' : 'password'}
                                            value={passphrase}
                                            onChange={(event) => setPassphrase(event.target.value)}
                                            maxLength={200}
                                            // not a login: keep password managers from offering to save it for this site
                                            autoComplete="off"
                                            data-1p-ignore
                                            data-lpignore="true"
                                            className="pr-10"
                                        />
                                        <button type="button" aria-label={showPassphrase ? 'Hide the passphrase' : 'Show the passphrase'} aria-pressed={showPassphrase} className="absolute right-2 top-1/2 -translate-y-1/2 rounded p-1 text-muted-foreground hover:text-foreground" onClick={() => setShowPassphrase((shown) => !shown)}>
                                            {showPassphrase ? <EyeOff className="size-4" /> : <Eye className="size-4" />}
                                        </button>
                                    </div>
                                    <p className={HINT}>With a passphrase the link alone is not enough. Tell it to the recipient another way (a call, another chat). After 5 wrong attempts the secret is destroyed.</p>
                                </div>

                                <div className="grid gap-6 sm:grid-cols-2">
                                    <div>
                                        <Label htmlFor={`${id}-expires`}>Expires after</Label>
                                        <Select value={expiresIn} onValueChange={setExpiresIn}>
                                            <SelectTrigger id={`${id}-expires`} className="mt-2"><SelectValue /></SelectTrigger>
                                            <SelectContent>
                                                {expiryOptions.map((option) => <SelectItem key={option} value={option}>{EXPIRY_LABELS[option] ?? option}</SelectItem>)}
                                            </SelectContent>
                                        </Select>
                                        {errors.expires_in && <p className={ERROR} role="alert">{errors.expires_in}</p>}
                                    </div>
                                    <div>
                                        <Label htmlFor={`${id}-opens`}>Can be opened</Label>
                                        <Select value={maxOpens} onValueChange={setMaxOpens}>
                                            <SelectTrigger id={`${id}-opens`} className="mt-2"><SelectValue /></SelectTrigger>
                                            <SelectContent>
                                                {Array.from({ length: limits.maxOpens }, (_, index) => index + 1).map((count) => <SelectItem key={count} value={String(count)}>{times(count)}</SelectItem>)}
                                            </SelectContent>
                                        </Select>
                                        {errors.max_opens && <p className={ERROR} role="alert">{errors.max_opens}</p>}
                                    </div>
                                </div>

                                <div>
                                    <Label htmlFor={`${id}-recipient`}>Only for one email address <span className="font-normal text-muted-foreground">(optional)</span></Label>
                                    <Input id={`${id}-recipient`} type="email" value={recipient} onChange={(event) => setRecipient(event.target.value)} maxLength={254} autoComplete="off" placeholder="name@example.com" className="mt-2" aria-invalid={!!errors.recipient_email} />
                                    <p className={errors.recipient_email ? ERROR : HINT} role={errors.recipient_email ? 'alert' : undefined}>
                                        {errors.recipient_email ?? 'To open the link, the recipient asks for a 6-digit code that is emailed to this address. The link is not sent for you: send it yourself.'}
                                    </p>
                                </div>

                                <div>
                                    <Label htmlFor={`${id}-label`}>Label <span className="font-normal text-muted-foreground">(optional)</span></Label>
                                    <Input id={`${id}-label`} value={label} onChange={(event) => setLabel(event.target.value)} maxLength={120} autoComplete="off" placeholder="Database password for Sam" className="mt-2" />
                                    <p className={errors.label ? ERROR : HINT} role={errors.label ? 'alert' : undefined}>
                                        {errors.label ?? 'A name for your own list below. It is not encrypted: do not put the secret here.'}
                                    </p>
                                </div>

                                <label className="flex items-start gap-2.5 text-sm">
                                    <input type="checkbox" className="mt-0.5 size-4 rounded border-input accent-primary" checked={notify} onChange={(event) => setNotify(event.target.checked)} />
                                    <span>
                                        Tell me when it is opened
                                        <span className="block text-[13px] text-muted-foreground">A notification with the label and the time. Never anything about the content.</span>
                                    </span>
                                </label>

                                <Button type="submit" className="gap-1.5" disabled={busy !== null}>
                                    <Lock className="size-4" />
                                    {busy ?? 'Create secret link'}
                                </Button>
                            </form>
                        )}
                    </section>

                    <aside aria-label="How it works" className="min-w-0 xl:max-w-md">
                        <h2 className={SECTION_LABEL}>How it works</h2>
                        <ul className="mt-3 space-y-3 text-sm text-muted-foreground">
                            <li className="flex gap-2.5"><ShieldCheck className="mt-0.5 size-4 shrink-0" style={{ color: TOOLS_COLOR }} />Your browser encrypts the secret with a new random key. The key becomes the last part of the link (after the # sign), which browsers never send to a server.</li>
                            <li className="flex gap-2.5"><ShieldCheck className="mt-0.5 size-4 shrink-0" style={{ color: TOOLS_COLOR }} />Looking at the link’s page uses nothing up. Only the recipient’s click on “Reveal” counts as an open.</li>
                            <li className="flex gap-2.5"><ShieldCheck className="mt-0.5 size-4 shrink-0" style={{ color: TOOLS_COLOR }} />With the last open, or when it expires, the encrypted content is deleted from the server. Only a status line stays in your list for {limits.keepDays} days.</li>
                            <li className="flex gap-2.5"><ShieldCheck className="mt-0.5 size-4 shrink-0" style={{ color: TOOLS_COLOR }} />Whoever has the whole link can open it. Send it only to the person it is for, and add a passphrase or an email address for anything important.</li>
                        </ul>
                    </aside>
                </div>

                <section aria-label="My links" className="mt-14">
                    <div className="flex flex-wrap items-end justify-between gap-2 border-b border-border pb-3">
                        <div>
                            <h2 className="text-lg font-semibold tracking-tight">My links</h2>
                            <p className="mt-0.5 text-sm text-muted-foreground">What you created and what happened to it. The content and the links themselves cannot be shown again.</p>
                        </div>
                    </div>
                    {links.length === 0 ? (
                        <div className="mt-6 rounded-lg border border-dashed border-border px-6 py-12 text-center">
                            <span className="mx-auto flex size-12 items-center justify-center rounded-full" style={{ background: tint(TOOLS_COLOR, 14), color: TOOLS_COLOR }} aria-hidden="true">
                                <KeyRound className="size-6" />
                            </span>
                            <p className="mt-4 text-base font-medium">No links yet</p>
                            <p className="mt-1 text-sm text-muted-foreground">Links you create show up here with their state.</p>
                        </div>
                    ) : (
                        <ul className="mt-2" aria-label="My links">
                            {links.map((link) => (
                                <li key={link.uuid} className="-mx-3 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-lg px-3 py-3 transition-colors hover:bg-muted/60">
                                    <div className="min-w-0 flex-1 basis-64">
                                        <p className="flex items-center gap-2">
                                            <span className={link.label ? 'truncate text-[15px] font-medium' : 'truncate text-[15px] text-muted-foreground'}>{link.label ?? 'No label'}</span>
                                            {link.has_passphrase && <Lock className="size-3.5 shrink-0 text-muted-foreground" aria-label="With a passphrase" />}
                                            {link.has_file && <Paperclip className="size-3.5 shrink-0 text-muted-foreground" aria-label="With a file" />}
                                            {link.recipient && <AtSign className="size-3.5 shrink-0 text-muted-foreground" aria-label={`Only for ${link.recipient}`} />}
                                        </p>
                                        <p className="mt-0.5 flex flex-wrap gap-x-1.5 text-[13px] text-muted-foreground">
                                            <span>Created {formatMoment(link.created_at)}</span>
                                            <span aria-hidden="true">·</span>
                                            <span>{link.ended_at ? `Ended ${formatMoment(link.ended_at)}` : `Expires ${formatMoment(link.expires_at)}`}</span>
                                            {link.recipient && (
                                                <>
                                                    <span aria-hidden="true">·</span>
                                                    <span className="truncate">Only for {link.recipient}</span>
                                                </>
                                            )}
                                        </p>
                                    </div>
                                    <SecretStateChip link={link} />
                                    <div className="w-28 text-right">
                                        {link.can_delete && (
                                            <Button type="button" variant="ghost" size="sm" className="h-8 gap-1.5 text-destructive hover:text-destructive" onClick={() => setDeleting(link)}>
                                                <Trash2 className="size-3.5" />
                                                Delete now
                                            </Button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>

            <AlertDialog open={deleting !== null} onOpenChange={(open) => { if (!open) setDeleting(null); }}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Delete this link now?</AlertDialogTitle>
                        <AlertDialogDescription>
                            {deleting?.label ? `“${deleting.label}”` : 'This link'} stops working at once and its encrypted content is deleted from the server. This cannot be undone.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Keep it</AlertDialogCancel>
                        <AlertDialogAction onClick={deleteLink} className="bg-destructive text-destructive-foreground hover:bg-destructive/90">Delete now</AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </AppLayout>
    );
}

/** The one moment the link exists: copy it, scan it, then it is gone from this page for good. */
function CreatedLink({ created, onAnother }: { created: Created; onAnother: () => void }) {
    const id = useId();

    return (
        <div className="space-y-6">
            <div>
                <h2 className="flex items-center gap-2 text-lg font-semibold tracking-tight">
                    <ShieldCheck className="size-5" style={{ color: TOOLS_COLOR }} />
                    Your link is ready
                </h2>
                <p className="mt-1 text-sm text-muted-foreground">Send it to the person it is for.</p>
            </div>

            <div>
                <Label htmlFor={`${id}-link`}>Secret link</Label>
                <div className="mt-2 flex gap-2">
                    <Input id={`${id}-link`} readOnly value={created.url} className="font-mono text-[13px]" onFocus={(event) => event.target.select()} />
                    <Button type="button" className="shrink-0 gap-1.5" onClick={() => void copyText(created.url, 'Link copied')}>
                        <Copy className="size-4" />
                        Copy link
                    </Button>
                </div>
            </div>

            <p className="flex gap-2.5 rounded-lg border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm" role="note">
                <TriangleAlert className="mt-0.5 size-4 shrink-0 text-amber-600" />
                <span>
                    <strong className="font-medium">Copy it now.</strong> The link contains the key. It exists only in this browser at this moment: it is not stored anywhere and cannot be
                    shown again once you leave or reload this page.
                </span>
            </p>

            <div className="flex flex-wrap items-start gap-6">
                <QrCode value={created.url} label="QR code of the secret link" />
                <ul className="min-w-0 flex-1 basis-56 space-y-2 text-sm">
                    <li><span className="text-muted-foreground">Expires:</span> {formatMoment(created.expiresAt)}</li>
                    <li><span className="text-muted-foreground">Can be opened:</span> {times(created.maxOpens)}</li>
                    {created.passphrase && <li className="flex gap-1.5"><Lock className="mt-0.5 size-4 shrink-0 text-muted-foreground" />Needs your passphrase. Send it another way than the link.</li>}
                    {created.recipient && <li className="flex gap-1.5"><AtSign className="mt-0.5 size-4 shrink-0 text-muted-foreground" />Only for {created.recipient}: they get a code by email when they open it.</li>}
                    <li className="text-[13px] text-muted-foreground">The QR code is drawn in your browser. Scan it with the phone that should open the link.</li>
                </ul>
            </div>

            <Button type="button" variant="outline" className="gap-1.5" onClick={onAnother}>
                <Plus className="size-4" />
                Create another
            </Button>
        </div>
    );
}
