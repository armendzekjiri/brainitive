import { useState } from 'react';
import { router } from '@inertiajs/react';
import { X } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import type { DocumentCollectionPerson, DocumentCollectionSummary } from '@/types';
import { type CollectionKind, DOCUMENT_COLLECTIONS } from './shared';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    workspace: { slug: string; name: string };
    collection: Pick<DocumentCollectionSummary, 'uuid' | 'name' | 'visibility' | 'creator'>;
    people: DocumentCollectionPerson[];
    members: { id: number; name: string; email: string }[];
    /** Whose collection this is (routes and words); documents unless said otherwise. */
    kind?: CollectionKind;
}

const OPTIONS = { preserveScroll: true, preserveState: true, onError: () => toast.error('That did not work. Try again.') } as const;

/** Who is invited to a collection, and with which role (for the people who manage it). */
export function PeopleDialog({ open, onOpenChange, workspace, collection, people, members, kind = DOCUMENT_COLLECTIONS }: Props) {
    const [userId, setUserId] = useState('');
    const [role, setRole] = useState<'viewer' | 'editor'>('viewer');
    const invited = new Set(people.map((p) => p.id));
    const candidates = members.filter((m) => !invited.has(m.id) && m.id !== collection.creator?.id);

    const invite = () => {
        if (!userId) return;
        router.post(route(kind.routes.invite, [workspace.slug, collection.uuid]), { user_id: Number(userId), role }, { ...OPTIONS, onSuccess: () => setUserId('') });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>People in “{collection.name}”</DialogTitle>
                    <DialogDescription>
                        {collection.visibility === 'workspace'
                            ? `Everyone in ${workspace.name} can already read this collection. Invite someone as editor to let them add ${kind.things}.`
                            : 'Only you, the people below and workspace admins can open this collection.'}
                    </DialogDescription>
                </DialogHeader>

                <div className="flex flex-wrap items-end gap-2">
                    <div className="min-w-0 flex-1">
                        <Select value={userId} onValueChange={setUserId}>
                            <SelectTrigger aria-label="Person to invite"><SelectValue placeholder={candidates.length ? 'Choose a member…' : 'Everyone is already invited'} /></SelectTrigger>
                            <SelectContent>
                                {candidates.map((m) => <SelectItem key={m.id} value={String(m.id)}>{m.name} <span className="text-muted-foreground">· {m.email}</span></SelectItem>)}
                            </SelectContent>
                        </Select>
                    </div>
                    <Select value={role} onValueChange={(value) => setRole(value as 'viewer' | 'editor')}>
                        <SelectTrigger aria-label="Role" className="w-28"><SelectValue /></SelectTrigger>
                        <SelectContent>
                            <SelectItem value="viewer">Can read</SelectItem>
                            <SelectItem value="editor">Can edit</SelectItem>
                        </SelectContent>
                    </Select>
                    <Button type="button" onClick={invite} disabled={!userId}>Invite</Button>
                </div>

                <ul className="mt-2 divide-y divide-border" aria-label="Invited people">
                    {collection.creator && (
                        <li className="flex items-center justify-between gap-3 py-2.5 text-sm">
                            <span className="min-w-0 truncate font-medium">{collection.creator.name}</span>
                            <span className="text-muted-foreground">Owner</span>
                        </li>
                    )}
                    {people.map((person) => (
                        <li key={person.id} className="flex items-center justify-between gap-3 py-2.5 text-sm">
                            <span className="min-w-0">
                                <span className="block truncate font-medium">{person.name}</span>
                                <span className="block truncate text-muted-foreground">{person.email}</span>
                            </span>
                            <span className="flex shrink-0 items-center gap-1">
                                <Select
                                    value={person.role}
                                    onValueChange={(value) => router.put(route(kind.routes.role, [workspace.slug, collection.uuid, person.id]), { role: value }, OPTIONS)}
                                >
                                    <SelectTrigger aria-label={`Role of ${person.name}`} className="h-8 w-28"><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="viewer">Can read</SelectItem>
                                        <SelectItem value="editor">Can edit</SelectItem>
                                    </SelectContent>
                                </Select>
                                <Button
                                    type="button" variant="ghost" size="icon" className="size-8 text-muted-foreground" aria-label={`Remove ${person.name}`}
                                    onClick={() => router.delete(route(kind.routes.remove, [workspace.slug, collection.uuid, person.id]), OPTIONS)}
                                >
                                    <X className="size-4" />
                                </Button>
                            </span>
                        </li>
                    ))}
                    {people.length === 0 && <li className="py-3 text-sm text-muted-foreground">Nobody is invited yet.</li>}
                </ul>
            </DialogContent>
        </Dialog>
    );
}
