import { useEffect, useState, type FormEvent } from "react";
import { CheckCircle2, Loader2, RefreshCw, Search, ShieldCheck, UserPlus, X } from "lucide-react";
import AdminDialog, { AdminDialogTitle } from "@/components/admin/AdminDialog";
import { assignedRole, type AdminJobRole } from "@/lib/adminAccess";
import { ApiError } from "@/lib/api";
import { getStaff, inviteStaff, updateStaff, type StaffAction, type StaffDirectory, type StaffMember } from "@/lib/adminStaff";

const roles: Record<AdminJobRole, { name: string; scope: string }> = {
    catalogue: { name: "Catalogue", scope: "Products, categories, stock and sales channels." },
    fulfilment: { name: "Fulfilment", scope: "Orders, labels, pickups and tracking." },
    content: { name: "Content", scope: "Blog, services, FAQs, media and hero slides." },
    manager: { name: "Manager", scope: "Full admin access, including staff permissions and payments." },
};

const statuses = {
    active: { label: "Active", colour: "bg-emerald-50 text-emerald-800" },
    invited: { label: "Invited", colour: "bg-sky-50 text-sky-800" },
    pending: { label: "Setup pending", colour: "bg-amber-50 text-amber-900" },
    unassigned: { label: "Needs approval", colour: "bg-slate-100 text-slate-700" },
    disabled: { label: "Disabled", colour: "bg-red-50 text-red-800" },
};

const field = "mt-1.5 block min-h-11 w-full rounded-md border border-slate-300 bg-white px-3 text-base font-normal text-slate-900 focus:border-sky-600 focus:outline-none focus:ring-2 focus:ring-sky-100 sm:text-sm";
const secondary = "rounded-md border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-[#10275c] hover:bg-slate-50 disabled:opacity-50";
const primary = "inline-flex min-h-11 items-center justify-center gap-2 rounded-md bg-[#10275c] px-4 py-2 text-sm font-semibold text-white hover:bg-[#173777] disabled:opacity-50";

function actionsFor(member: StaffMember): StaffAction[] {
    switch (member.status) {
        case "active": return ["assign", "recover", "disable"];
        case "invited":
        case "pending": return ["activate", "assign", "disable"];
        case "unassigned": return ["assign", "disable"];
        case "disabled": return ["assign"];
    }
}

type EditorProps = {
    member: StaffMember | null;
    onClose: () => void;
    onSuccess: (message: string) => void;
};

function StaffEditor({ member, onClose, onSuccess }: EditorProps) {
    const actions = member ? actionsFor(member) : [];
    const [action, setAction] = useState<StaffAction | "invite">(member ? actions[0] : "invite");
    const [role, setRole] = useState<AdminJobRole | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState("");
    const [email, setEmail] = useState("");
    const needsRole = action === "invite" || action === "assign";
    const send = member?.activation_pending ? "Resend" : "Send";
    const labels = {
        invite: "Send invitation",
        assign: member?.status === "disabled" ? "Restore access" : member?.job_role ? "Change role" : "Assign role",
        activate: member?.status === "invited" ? `${send} invitation` : `${send} activation email`,
        recover: "Reset authenticator",
        disable: "Disable access",
    };
    const details = {
        invite: "We’ll email a one-time link to set a password and connect an authenticator app.",
        assign: member?.status === "active"
            ? "This signs the staff member out on all devices. They can sign in again with their existing authenticator."
            : "Save the role first. Then open Manage again to send a new setup link.",
        activate: "We’ll send a new setup link to the email shown above. Any previous link will stop working.",
        recover: "Ask the staff member to try a recovery code first. A reset signs them out, removes their authenticator and recovery codes, and emails a new setup link. They must also change their password.",
        disable: "This signs the staff member out on all devices and removes their access, authenticator and recovery codes.",
    };

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (saving || (needsRole && !role)) return;
        const data = new FormData(event.currentTarget);
        const password = String(data.get("current_password") || "");
        if (!password || !data.has("identity_verified")) {
            setError("Confirm the identity check and enter your own password.");
            return;
        }
        const confirmation = { current_password: password, identity_verified: true as const };
        event.currentTarget.querySelector<HTMLInputElement>('[name="current_password"]').value = "";
        setSaving(true);
        setError("");
        try {
            const result = action === "invite"
                ? await inviteStaff({
                    ...confirmation, name: String(data.get("name")).trim(), email: email.trim(), job_role: role,
                })
                : await updateStaff(member.id, action, confirmation, role);
            onSuccess(result.message);
        } catch (err) {
            setError(err instanceof ApiError && err.status < 500
                ? err.message : "We couldn’t confirm the change. Close this window and refresh the list before trying again.");
        } finally {
            setSaving(false);
        }
    }

    return (
        <AdminDialog onClose={() => { if (!saving) onClose(); }}>
            <div className="flex max-h-[90dvh] w-full max-w-lg flex-col overflow-hidden rounded-xl bg-white shadow-xl">
                <div className="flex items-center justify-between gap-3 border-b border-slate-200 px-5 py-4">
                    <AdminDialogTitle className="text-xl font-bold text-[#10275c]">
                        {member ? "Manage access" : "Invite staff"}
                    </AdminDialogTitle>
                    <button type="button" aria-label="Close" disabled={saving} onClick={onClose} className="rounded p-1 text-slate-500 hover:bg-slate-100">
                        <X aria-hidden="true" className="h-5 w-5" />
                    </button>
                </div>
                <form onSubmit={submit} className="overflow-y-auto p-5 text-sm text-slate-800">
                    <fieldset disabled={saving} className="min-w-0 space-y-4">
                        {member ? (
                            <>
                                <div className="[overflow-wrap:anywhere]">
                                    <p className="font-semibold text-[#10275c]">{member.name}</p>
                                    <p className="text-slate-600">{member.email}</p>
                                </div>
                                <label className="block font-medium">Action
                                    <select className={field} value={action} onChange={event => {
                                        setAction(event.target.value as StaffAction);
                                        setRole(null);
                                        setError("");
                                    }}>
                                        {actions.map(key => <option key={key} value={key}>{labels[key]}</option>)}
                                    </select>
                                </label>
                            </>
                        ) : (
                            <>
                                <label className="block font-medium">Full name
                                    <input className={field} name="name" autoComplete="off" maxLength={255} required />
                                </label>
                                <label className="block font-medium">Work email
                                    <input className={field} name="email" type="email" autoComplete="off" maxLength={255} required
                                        value={email} onChange={event => setEmail(event.target.value)} />
                                </label>
                            </>
                        )}
                        {needsRole && (
                            <div>
                                <label className="block font-medium">Job role
                                    <select className={field} required value={role ?? ""} onChange={event => setRole(assignedRole(event.target.value))}>
                                        <option value="">Select a role</option>
                                        {Object.entries(roles).map(([key, option]) => (
                                            <option key={key} value={key} disabled={key === member?.job_role}>{option.name}</option>
                                        ))}
                                    </select>
                                </label>
                                {role && <p className="mt-1.5 text-slate-600">{roles[role].scope}</p>}
                            </div>
                        )}
                        <p className={`rounded-md p-3 leading-5 ${action === "disable" || action === "recover" ? "bg-amber-50 text-amber-950" : "bg-sky-50 text-sky-950"}`}>
                            {details[action]}
                        </p>
                        <div key={`${action}-${role}-${email}`} className="space-y-4">
                            <label className="flex items-start gap-2.5">
                                <input className="mt-0.5 h-4 w-4 shrink-0 accent-[#10275c]" type="checkbox" name="identity_verified" required />
                                {action === "recover" ? "I verified this person’s identity and lost device report through a second trusted channel."
                                    : "I verified this person’s identity and approve this change."}
                            </label>
                            <label className="block font-medium">Your manager password
                                <input className={field} name="current_password" type="password" autoComplete="current-password" required />
                            </label>
                        </div>
                        {error && <p role="alert" className="text-red-700">{error}</p>}
                        <div className="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
                            <button type="button" className={secondary} onClick={onClose}>Cancel</button>
                            <button type="submit" className={action === "disable" ? "min-h-11 rounded-md bg-red-700 px-4 font-semibold text-white hover:bg-red-800" : primary}>
                                {saving ? "Saving…" : labels[action]}
                            </button>
                        </div>
                    </fieldset>
                </form>
            </div>
        </AdminDialog>
    );
}

function securityNote(member: StaffMember) {
    if (member.status === "invited" || member.status === "pending") {
        return member.activation_pending ? "Link issued" : "No active link";
    }
    if (member.status === "active" && member.password_change_required) return "Password change due";
    return null;
}

export default function StaffAccess() {
    const [directory, setDirectory] = useState<StaffDirectory>();
    const [attempt, setAttempt] = useState(0);
    const [error, setError] = useState(false);
    const [message, setMessage] = useState("");
    const [search, setSearch] = useState("");
    const [editor, setEditor] = useState<{ member: StaffMember | null }>();

    useEffect(() => {
        const controller = new AbortController();
        getStaff(controller.signal).then(data => {
            if (!controller.signal.aborted) setDirectory(data);
        }).catch(() => {
            if (!controller.signal.aborted) setError(true);
        });
        return () => controller.abort();
    }, [attempt]);

    function refresh() {
        setDirectory(undefined);
        setError(false);
        setAttempt(value => value + 1);
    }

    function saved(result: string) {
        setEditor(undefined);
        setMessage(result);
        setSearch("");
        refresh();
    }

    const term = search.trim().toLowerCase();
    const members = directory?.staff.filter(member => `${member.name} ${member.email}`.toLowerCase().includes(term));
    return (
        <div className="mx-auto max-w-6xl space-y-6">
            <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 className="text-3xl font-bold text-[#10275c]">Staff access</h1>
                    <p className="mt-1 text-sm text-slate-600">Invite colleagues, assign roles and help staff recover access.</p>
                </div>
                <button type="button" className={primary} disabled={!directory} onClick={() => setEditor({ member: null })}>
                    <UserPlus aria-hidden="true" className="h-4 w-4" /> Invite staff
                </button>
            </div>
            {message && <p role="status" className="flex items-start gap-2 rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">
                <CheckCircle2 aria-hidden="true" className="h-5 w-5 shrink-0" />{message}
            </p>}
            {error ? (
                <div role="alert" className="rounded-lg border border-red-200 bg-white p-6 text-center">
                    <p className="mb-3 text-red-700">Couldn’t load staff accounts.</p>
                    <button type="button" className={secondary} onClick={refresh}>Try again</button>
                </div>
            ) : !directory ? (
                <p role="status" className="flex items-center gap-2 text-slate-600"><Loader2 aria-hidden="true" className="h-5 w-5 animate-spin" />Loading staff accounts…</p>
            ) : (
                <section aria-label="Staff accounts" className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                    <div className="flex flex-col gap-3 border-b border-slate-200 p-4 sm:flex-row sm:items-center sm:justify-between">
                        <h2 className="flex items-center gap-2 font-semibold text-[#10275c]">
                            <ShieldCheck aria-hidden="true" className="h-5 w-5 text-sky-700" />Staff accounts ({directory.staff.length})
                        </h2>
                        <div className="flex items-center gap-2">
                            <div className="relative min-w-0 flex-1">
                                <Search aria-hidden="true" className="absolute left-3 top-3 h-4 w-4 text-slate-400" />
                                <input type="search" aria-label="Search staff" placeholder="Search by name or email" value={search} onChange={event => setSearch(event.target.value)}
                                    className="min-h-10 w-full rounded-md border border-slate-300 pl-9 pr-3 text-base outline-none focus:border-sky-600 focus:ring-2 focus:ring-sky-100 sm:w-64 sm:text-sm" />
                            </div>
                            <button type="button" className="rounded-md border border-slate-300 p-2.5 text-slate-600 hover:bg-slate-50" aria-label="Refresh staff accounts" onClick={() => { setMessage(""); refresh(); }}>
                                <RefreshCw aria-hidden="true" className="h-4 w-4" />
                            </button>
                        </div>
                    </div>
                    <ul className="divide-y divide-slate-200">
                        {members.map(member => {
                            const own = member.id === directory.current_id;
                            const status = statuses[member.status];
                            const note = securityNote(member);
                            return (
                                <li key={member.id} className="grid grid-cols-[1fr_auto] items-center gap-3 p-4 md:grid-cols-[minmax(0,1fr)_7rem_10rem_6rem] md:px-5 md:py-5">
                                    <div className="col-span-2 min-w-0 [overflow-wrap:anywhere] md:col-span-1">
                                        <p className="font-semibold text-[#10275c]">{member.name} {own && <span className="text-sm font-normal text-slate-500">(you)</span>}</p>
                                        <p className="text-sm text-slate-600">{member.email}</p>
                                    </div>
                                    <p className="text-sm font-medium text-slate-700">{member.job_role ? roles[member.job_role].name : "Unassigned"}</p>
                                    <div>
                                        <span className={`inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ${status.colour}`}>{status.label}</span>
                                        {note && <p className="mt-1 text-xs text-slate-600">{note}</p>}
                                    </div>
                                    {!own && <button type="button" className={`${secondary} col-span-2 md:col-span-1`} aria-label={`Manage ${member.email}`} onClick={() => setEditor({ member })}>
                                        Manage
                                    </button>}
                                </li>
                            );
                        })}
                    </ul>
                    {!members.length && <p className="p-8 text-center text-sm text-slate-600">{term ? "No staff match your search." : "No staff accounts yet."}</p>}
                </section>
            )}
            {editor && <StaffEditor member={editor.member} onClose={() => setEditor(undefined)} onSuccess={saved} />}
        </div>
    );
}
