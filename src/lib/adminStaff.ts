import type { AdminJobRole } from "@/lib/adminAccess";
import { apiFetch } from "@/lib/api";

export type StaffMember = {
    id: number;
    name: string;
    email: string;
    job_role: AdminJobRole | null;
    status: "unassigned" | "invited" | "pending" | "active" | "disabled";
    password_change_required: boolean;
    activation_pending: boolean;
};

export type StaffDirectory = {
    current_id: number;
    staff: StaffMember[];
};

export type StaffAction = "assign" | "activate" | "recover" | "disable";
type Confirmation = { current_password: string; identity_verified: true };
type Result = { message: string };

export function getStaff(signal: AbortSignal) {
    return apiFetch<StaffDirectory>("/admin/staff", { signal, cache: "no-store" });
}

export function inviteStaff(details: Confirmation & { name: string; email: string; job_role: AdminJobRole }) {
    return apiFetch<Result>("/admin/staff", { method: "POST", body: JSON.stringify(details) });
}

export function updateStaff(id: number, action: StaffAction, confirmation: Confirmation, job?: AdminJobRole) {
    const body = action === "assign" ? { ...confirmation, job_role: job } : confirmation;
    return apiFetch<Result>(`/admin/staff/${id}/${action}`, { method: "POST", body: JSON.stringify(body) });
}
