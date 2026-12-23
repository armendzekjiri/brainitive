import { FormEvent, ReactNode, useEffect, useId, useRef, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import axios from 'axios';
import { Copy, Download, KeyRound, Link2Off, Lock, Mail, Paperclip, ShieldCheck, TriangleAlert } from 'lucide-react';
import { Toaster } from 'sonner';
import ApplicationLogo from '@/components/ApplicationLogo';
import { LegalFooterLinks } from '@/components/legal/LegalFooterLinks';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { copyText, formatBytes, formatMoment, times } from '@/components/tools/shared';
import { cryptoAvailable, decryptFile, decryptPayload, deriveKeys, fromBase64Url, parseLinkKey, parseRevealEnvelope, type Bytes } from '@/lib/secrets/crypto';
import type { ToolSecretOpenInfo } from '@/types';

interface Revealed {
    text: string;
    file: { name: string; size: number; url: string } | null;
    /** The secret named a file but it could not be delivered or decrypted. */
    fileMissing: boolean;
    opensLeft: number;
}

/** What the server said about a failed request, whatever the response type was. */
function answerOf(error: unknown): { status: number | null; state: string | null; attemptsLeft: number | null; retryAfter: number | null } {
    if (!axios.isAxiosError(error) || !error.response) {
        return { status: null, state: null, attemptsLeft: null, retryAfter: null };
    }
    let data: unknown = error.response.data;
    try {
        if (data instanceof ArrayBuffer) data = JSON.parse(new TextDecoder().decode(data));
    } catch {
        data = null;
    }
    const body = (typeof data === 'object' && data !== null ? data : {}) as { state?: unknown; attempts_left?: unknown; retry_after?: unknown };

    return {
        status: error.response.status,
        state: typeof body.state === 'string' ? body.state : null,
        attemptsLeft: typeof body.attempts_left === 'number' ? body.attempts_left : null,
        retryAfter: typeof body.retry_after === 'number' ? body.retry_after : null,
    };
}

/**
 * The key has done its work: take it out of the address bar AND out of the history entry. Inertia keeps the
 * page's URL, fragment included, in `history.state` and in memory (it writes it back on later saves), so a plain
 * `history.replaceState` with the old state would leave the key there. A client-side `router.replace` to the
 * same page without the fragment cleans both; `preserveState` keeps this component (and the revealed secret).
 */
function forgetKeyInAddress(): void {
    const path = window.location.pathname;
    try {
        router.replace({ url: path, preserveState: true, preserveScroll: true });
    } catch {
        const state = window.history.state as { page?: { url?: string } } | null;
        window.history.replaceState(state?.page ? { ...state, page: { ...state.page, url: path } } : state, '', path);
    }
}

/** The id of this link, from the address (the server does not repeat it to the page). */
const linkId = () => window.location.pathname.split('/').filter(Boolean).pop() ?? '';

/**
 * The recipient's page of a secret link (Tools, v1.56.0; PublicToolSecretController). Public, no account.
 * Opening this page uses nothing up: only "Reveal" asks the server for the (encrypted) secret, which is then
 * decrypted here with the key from the link's fragment. The key never leaves this page.
 */
export default function SecretOpen({ secret }: { secret: ToolSecretOpenInfo | null }) {
    const id = useId();
    /** undefined: not read yet (first render); null: missing or damaged */
    const [linkKey, setLinkKey] = useState<Bytes | null | undefined>(undefined);
    const [supported, setSupported] = useState(true);
    const [gone, setGone] = useState(secret === null);
    const [destroyed, setDestroyed] = useState(false);
    const [passphrase, setPassphrase] = useState('');
    const [code, setCode] = useState('');
    const [codeSent, setCodeSent] = useState(false);
    /** Seconds until another code may be asked for. */
    const [codeWait, setCodeWait] = useState(0);
    const [sendingCode, setSendingCode] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [revealed, setRevealed] = useState<Revealed | null>(null);
    /** The open was spent but this browser could not decrypt the answer. */
    const [undecryptable, setUndecryptable] = useState(false);
    const fileUrl = useRef<string | null>(null);

    useEffect(() => {
        setSupported(cryptoAvailable());
        // the key is the fragment. Read it again when only the fragment changes (the whole link pasted over a
        // cut-off one is no new page load); taking it out of the address after a reveal fires no such event
        const readKey = () => setLinkKey(parseLinkKey(window.location.hash));
        readKey();
        window.addEventListener('hashchange', readKey);
        return () => {
            window.removeEventListener('hashchange', readKey);
            if (fileUrl.current) URL.revokeObjectURL(fileUrl.current);
        };
    }, []);

    useEffect(() => {
        if (codeWait <= 0) return;
        const timer = window.setTimeout(() => setCodeWait((seconds) => Math.max(0, seconds - 1)), 1000);
        return () => window.clearTimeout(timer);
    }, [codeWait]);

    /** Answers both requests can get. True when it was one of them. */
    const handleCommon = (answer: ReturnType<typeof answerOf>): boolean => {
        if (answer.status === 404 || answer.state === 'gone') {
            setGone(true);
        } else if (answer.state === 'key_wrong') {
            setLinkKey(null);
        } else if (answer.status === 419) {
            setError('This page is out of date. Reload it and try again. Nothing was used up.');
        } else if (answer.status === 429 && answer.state === null) {
            setError('Too many attempts from this connection. Wait a minute and try again.');
        } else {
            return false;
        }
        return true;
    };

    const sendCode = async () => {
        if (!secret || !linkKey || sendingCode || codeWait > 0) return;
        setError(null);
        setNotice(null);
        setSendingCode(true);
        try {
            const keys = await deriveKeys(linkKey, fromBase64Url(secret.salt), null, null);
            const { data } = await axios.post<{ retry_after?: number | null }>(route('tools.secrets.code', { id: linkId() }), { access: keys.access });
            setCodeSent(true);
            setCodeWait(data.retry_after ?? 60);
            setNotice('A code is on its way to the email address the sender chose. It works for 10 minutes.');
        } catch (failure) {
            const answer = answerOf(failure);
            if (handleCommon(answer)) return;
            if (answer.state === 'wait') {
                setCodeSent(true);
                setCodeWait(answer.retryAfter ?? 60);
                setNotice('A code was sent a moment ago. Check your inbox, or ask again in a minute.');
            } else if (answer.state === 'limited') {
                setError('Too many codes were sent to this email address in the last hour. Try again later.');
            } else if (answer.state === 'exhausted') {
                setError('No more codes can be sent for this link. Ask the sender for a new one.');
            } else {
                setError('The code could not be sent. Try again in a moment.');
            }
        } finally {
            setSendingCode(false);
        }
    };

    const reveal = async (event: FormEvent) => {
        event.preventDefault();
        if (!secret || !linkKey || busy) return;
        if (secret.needs_code && !/^\d{6}$/.test(code.trim())) {
            setError(codeSent ? 'Enter the 6-digit code from the email.' : 'Ask for a code first: it is emailed to the address the sender chose.');
            return;
        }
        if (secret.needs_passphrase && passphrase === '') {
            setError('Enter the passphrase.');
            return;
        }
        setError(null);
        setNotice(null);
        setBusy(true);

        let answer: ArrayBuffer;
        let keys: Awaited<ReturnType<typeof deriveKeys>>;
        try {
            keys = await deriveKeys(linkKey, fromBase64Url(secret.salt), secret.needs_passphrase ? passphrase : null, secret.iterations);
            const response = await axios.post<ArrayBuffer>(
                route('tools.secrets.reveal', { id: linkId() }),
                { access: keys.access, proof: keys.proof, code: secret.needs_code ? code.trim() : null },
                { responseType: 'arraybuffer' },
            );
            answer = response.data;
        } catch (failure) {
            setBusy(false);
            if (!axios.isAxiosError(failure)) {
                // the keys could not be derived (settings this page refuses, such as too few key-derivation rounds): nothing was asked
                setError('This link has settings this page does not accept, so it was not opened. Ask the sender for a new one.');
                return;
            }
            const result = answerOf(failure);
            if (handleCommon(result)) return;
            switch (result.state) {
                case 'destroyed':
                    setDestroyed(true);
                    break;
                case 'passphrase_wrong':
                    setError(`Wrong passphrase. ${result.attemptsLeft === 1 ? 'One more wrong attempt' : `${result.attemptsLeft ?? 'A few'} more wrong attempts`} and the secret is destroyed.`);
                    break;
                case 'passphrase_required':
                    setError('Enter the passphrase.');
                    break;
                case 'code_wrong':
                    setError(`Wrong code. ${result.attemptsLeft === 1 ? 'One try' : `${result.attemptsLeft ?? 'A few'} tries`} left with this code.`);
                    break;
                case 'code_spent':
                    setCode('');
                    setError('Too many wrong tries: this code no longer works. Ask for a new one.');
                    break;
                case 'code_expired':
                    setCode('');
                    setError('This code has expired. Ask for a new one.');
                    break;
                case 'code_required':
                    setError('Ask for a code first: it is emailed to the address the sender chose.');
                    break;
                default:
                    // not a server answer about the secret (offline, a server error): nothing is known to be used up
                    setError(result.status === null ? 'No connection to the server. Check your network and try again.' : 'Something went wrong on the server. Try again in a moment.');
            }
            return;
        }

        // from here on the open is spent: whatever happens, do not ask the server again
        try {
            const envelope = parseRevealEnvelope(answer);
            const content = await decryptPayload(keys, envelope.payload);
            let file: Revealed['file'] = null;
            let fileMissing = false;
            if (content.file) {
                try {
                    if (!envelope.file) throw new Error('no file in the answer');
                    const bytes = await decryptFile(keys, envelope.file);
                    // octet-stream whatever the sender's type was: the browser must download it, never show it
                    fileUrl.current = URL.createObjectURL(new Blob([bytes], { type: 'application/octet-stream' }));
                    file = { name: content.file.name || 'file', size: bytes.length, url: fileUrl.current };
                } catch {
                    fileMissing = true;
                }
            }
            setRevealed({ text: content.text, file, fileMissing, opensLeft: envelope.opensLeft });
            setPassphrase('');
            setCode('');
            forgetKeyInAddress();
        } catch {
            setUndecryptable(true);
        } finally {
            setBusy(false);
        }
    };

    if (gone) {
        return (
            <Shell title="Link not available">
                <Centered icon={<Link2Off className="h-7 w-7" />} title="This secret is no longer available">
                    It was already opened, has expired or was deleted, or the link is not right. Ask the person who sent it for a new one.
                </Centered>
            </Shell>
        );
    }
    if (destroyed) {
        return (
            <Shell title="Secret destroyed">
                <Centered icon={<TriangleAlert className="h-7 w-7" />} title="The secret was destroyed">
                    The passphrase was wrong too many times, so the secret was deleted. Ask the person who sent it for a new link.
                </Centered>
            </Shell>
        );
    }
    if (undecryptable) {
        return (
            <Shell title="Could not decrypt">
                <Centered icon={<TriangleAlert className="h-7 w-7" />} title="The secret could not be decrypted">
                    The server delivered it, but this browser could not decrypt it, and this used up one open of the link. Ask the person who sent it for a new one.
                </Centered>
            </Shell>
        );
    }

    if (revealed) {
        return (
            <Shell title="Your secret">
                <div className="mx-auto w-full max-w-xl">
                    <h1 className="flex items-center gap-2 text-2xl font-semibold tracking-tight">
                        <ShieldCheck className="size-6 text-[#69A748]" />
                        Here is the secret
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">It was decrypted in your browser. Keep it somewhere safe now: this page forgets it when you close it.</p>

                    {revealed.text !== '' && (
                        <div className="mt-6">
                            <div className="flex items-end justify-between gap-2">
                                <Label htmlFor={`${id}-secret`}>Secret</Label>
                                <Button type="button" variant="outline" size="sm" className="h-8 gap-1.5" onClick={() => void copyText(revealed.text, 'Copied')}>
                                    <Copy className="size-3.5" />
                                    Copy
                                </Button>
                            </div>
                            <Textarea id={`${id}-secret`} readOnly value={revealed.text} rows={Math.min(14, Math.max(3, revealed.text.split('\n').length + 1))} spellCheck={false} className="mt-2 font-mono text-[13px]" data-testid="revealed-secret" />
                        </div>
                    )}

                    {revealed.file && (
                        <div className="mt-6 flex items-center gap-3 rounded-md border border-input px-3 py-2.5 text-sm">
                            <Paperclip className="size-4 shrink-0 text-muted-foreground" />
                            <span className="min-w-0 flex-1 truncate">{revealed.file.name}</span>
                            <span className="shrink-0 text-muted-foreground">{formatBytes(revealed.file.size)}</span>
                            <Button asChild size="sm" className="h-8 shrink-0 gap-1.5">
                                <a href={revealed.file.url} download={revealed.file.name}>
                                    <Download className="size-3.5" />
                                    Download
                                </a>
                            </Button>
                        </div>
                    )}
                    {revealed.fileMissing && (
                        <p className="mt-6 rounded-lg border border-destructive/40 bg-destructive/5 px-4 py-3 text-sm text-destructive" role="alert">
                            A file belongs to this secret, but it could not be loaded.
                        </p>
                    )}

                    <p className="mt-6 rounded-lg border border-border bg-muted/40 px-4 py-3 text-sm text-muted-foreground" role="status">
                        {revealed.opensLeft > 0
                            ? `This link can be opened ${times(revealed.opensLeft)} more. Each “Reveal” counts.`
                            : 'That was the last time this link could be opened. The secret is now deleted from the server.'}
                    </p>
                </div>
            </Shell>
        );
    }

    const ready = secret !== null && linkKey !== undefined && linkKey !== null && supported;

    return (
        <Shell title="A secret was shared with you">
            <div className="mx-auto w-full max-w-xl">
                <div className="mb-5 flex h-14 w-14 items-center justify-center rounded-2xl bg-[#7C3AED]/10 text-[#7C3AED]">
                    <KeyRound className="h-7 w-7" />
                </div>
                <h1 className="text-2xl font-semibold tracking-tight">Someone shared a secret with you</h1>
                <p className="mt-2 text-sm text-muted-foreground">
                    It is encrypted, and the key is part of your link: it is decrypted here in your browser, and the server never sees it. Looking at this page uses nothing up.
                </p>

                {secret && (
                    <ul className="mt-5 space-y-1.5 text-sm">
                        <li><span className="text-muted-foreground">Can still be opened:</span> {times(secret.opens_left)}</li>
                        <li><span className="text-muted-foreground">Expires:</span> {formatMoment(secret.expires_at)}</li>
                    </ul>
                )}

                {!supported ? (
                    <Problem title="This browser cannot decrypt on this page">
                        Decrypting needs a secure connection (https) and a current browser. Open the link in another browser. Nothing was used up.
                    </Problem>
                ) : linkKey === null ? (
                    <Problem title="This link is incomplete">
                        Its last part, after the # sign, is missing or damaged, and that part is the key. Copy the whole link again, or ask the sender to send it once more. Nothing was used up.
                    </Problem>
                ) : (
                    <form onSubmit={reveal} className="mt-6 space-y-5" noValidate>
                        {secret?.needs_code && (
                            <div>
                                <Label htmlFor={`${id}-code`} className="flex items-center gap-1.5"><Mail className="size-4 text-muted-foreground" />Code from your email</Label>
                                <p className="mt-1 text-[13px] text-muted-foreground">
                                    This secret is for one email address only. Ask for a code: it is sent to the address the sender chose, and you enter it here.
                                </p>
                                <div className="mt-2 flex gap-2">
                                    <Input id={`${id}-code`} value={code} onChange={(event) => setCode(event.target.value.replace(/\D/g, '').slice(0, 6))} inputMode="numeric" autoComplete="one-time-code" placeholder="6 digits" maxLength={6} className="w-36 font-mono tracking-widest" />
                                    <Button type="button" variant="outline" onClick={() => void sendCode()} disabled={!ready || sendingCode || codeWait > 0}>
                                        {sendingCode ? 'Sending…' : codeWait > 0 ? `New code in ${codeWait} s` : codeSent ? 'Send a new code' : 'Email me a code'}
                                    </Button>
                                </div>
                            </div>
                        )}

                        {secret?.needs_passphrase && (
                            <div>
                                <Label htmlFor={`${id}-passphrase`} className="flex items-center gap-1.5"><Lock className="size-4 text-muted-foreground" />Passphrase</Label>
                                <p className="mt-1 text-[13px] text-muted-foreground">The sender protected this secret with a passphrase and told it to you another way. After 5 wrong attempts the secret is destroyed.</p>
                                <Input id={`${id}-passphrase`} type="password" value={passphrase} onChange={(event) => setPassphrase(event.target.value)} autoComplete="off" data-1p-ignore data-lpignore="true" maxLength={200} className="mt-2" />
                            </div>
                        )}

                        {notice && <p className="text-sm text-muted-foreground" role="status">{notice}</p>}
                        {error && <p className="rounded-lg border border-destructive/40 bg-destructive/5 px-4 py-3 text-sm text-destructive" role="alert">{error}</p>}

                        <div>
                            <Button type="submit" className="gap-1.5" disabled={!ready || busy}>
                                <KeyRound className="size-4" />
                                {busy ? 'Opening…' : 'Reveal the secret'}
                            </Button>
                            <p className="mt-2 text-[13px] text-muted-foreground">This uses one of the times the link can be opened.</p>
                        </div>
                    </form>
                )}
            </div>
        </Shell>
    );
}

/** The page frame: no app chrome, never indexed. */
function Shell({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="flex min-h-screen flex-col bg-background text-foreground">
            <Head title={title}>
                <meta name="robots" content="noindex, nofollow" />
                <meta name="referrer" content="no-referrer" />
            </Head>
            <header className="flex items-center justify-between border-b px-6 py-3">
                <ApplicationLogo className="h-7 w-auto" />
                <span className="text-xs text-muted-foreground">One-time secret · encrypted in the browser</span>
            </header>
            <main className="flex flex-1 flex-col px-6 py-10">{children}</main>
            <LegalFooterLinks className="mb-6 px-4 text-center text-xs text-muted-foreground" linkClassName="hover:text-foreground" />
            {/* "Copied": this page has no app layout around it */}
            <Toaster richColors position="bottom-right" closeButton />
        </div>
    );
}

function Centered({ icon, title, children }: { icon: ReactNode; title: string; children: ReactNode }) {
    return (
        <div className="flex flex-1 flex-col items-center justify-center text-center">
            <div className="mb-5 flex h-14 w-14 items-center justify-center rounded-2xl bg-muted text-muted-foreground">{icon}</div>
            <h1 className="mb-2 text-2xl font-bold">{title}</h1>
            <p className="max-w-sm text-muted-foreground">{children}</p>
        </div>
    );
}

function Problem({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="mt-6 rounded-lg border border-border bg-muted/40 px-4 py-4" role="alert">
            <p className="flex items-center gap-2 text-sm font-medium">
                <TriangleAlert className="size-4 text-amber-600" />
                {title}
            </p>
            <p className="mt-1.5 text-sm text-muted-foreground">{children}</p>
        </div>
    );
}
