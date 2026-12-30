import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ApiError, apiFetch } from "@/lib/api";
import type { StaffMember } from "@/lib/adminStaff";
import StaffAccess from "./StaffAccess";

vi.mock("@/lib/api", async original => ({
    ...await original<typeof import("@/lib/api")>(),
    apiFetch: vi.fn(),
}));

const request = vi.mocked(apiFetch);
const own: StaffMember = {
    id: 1, name: "Alex Cole", email: "alex@example.test", job_role: "super_admin", status: "active",
    password_change_required: false, activation_pending: false,
};
const colleague: StaffMember = { ...own, id: 2, name: "Sam Cole", email: "sam@example.test", job_role: "admin" };
const directory = (member = colleague) => ({ current_id: own.id, staff: [own, member] });
const confirmation = { identity_verified: true, current_password: "fixture-password" };

function expectPost(path: string, data: object) {
    const [target, options] = request.mock.calls[1];
    expect(target).toBe(path);
    expect(options.method).toBe("POST");
    expect(JSON.parse(String(options.body))).toEqual(data);
}

async function manage(member: StaffMember) {
    request.mockResolvedValueOnce(directory(member));
    render(<StaffAccess />);
    fireEvent.click(await screen.findByRole("button", { name: "Manage sam@example.test" }));
    return within(screen.getByRole("dialog"));
}

function confirmChange(label: string) {
    const dialog = within(screen.getByRole("dialog"));
    fireEvent.click(dialog.getByRole("checkbox"));
    fireEvent.change(dialog.getByLabelText("Your Super Admin password"), { target: { value: confirmation.current_password } });
    fireEvent.click(dialog.getByRole("button", { name: label }));
}

describe("Staff access", () => {
    beforeEach(() => { request.mockReset(); });
    afterEach(cleanup);

    it("loads private data, supports search and never offers self changes", async () => {
        request.mockResolvedValueOnce(directory());
        render(<StaffAccess />);
        await screen.findByText("alex@example.test");
        expect(screen.getByText("Super Admin")).toBeVisible();
        expect(screen.getByText("Admin")).toBeVisible();
        expect(request).toHaveBeenCalledWith("/admin/staff", expect.objectContaining({ cache: "no-store" }));
        expect(screen.queryByRole("button", { name: "Manage alex@example.test" })).toBeNull();
        fireEvent.change(screen.getByRole("searchbox"), { target: { value: "SAM@" } });
        expect(screen.queryByText("alex@example.test")).toBeNull();
        expect(screen.getByText("sam@example.test")).toBeInTheDocument();
        fireEvent.change(screen.getByRole("searchbox"), { target: { value: "missing" } });
        expect(screen.getByText("No staff match your search.")).toBeInTheDocument();
    });

    it("requires a deliberate role, identity check and Super Admin password before inviting", async () => {
        request.mockResolvedValueOnce(directory()).mockResolvedValueOnce({ message: "Invitation sent." }).mockResolvedValueOnce(directory());
        render(<StaffAccess />);
        await screen.findByText("alex@example.test");
        fireEvent.click(screen.getByRole("button", { name: "Invite staff" }));
        const dialog = within(screen.getByRole("dialog"));
        const role = dialog.getByRole("combobox", { name: "Role" });
        expect(role).toHaveValue("");
        expect(within(role).getAllByRole("option").map(option => option.textContent)).toEqual([
            "Select a role", "Admin", "Super Admin",
        ]);
        fireEvent.change(dialog.getByLabelText("Full name"), { target: { value: "  Pat Smith " } });
        fireEvent.change(dialog.getByLabelText("Work email"), { target: { value: "pat@example.test" } });
        fireEvent.change(role, { target: { value: "admin" } });
        expect(dialog.getByText(/Manage products, sales channels, orders/)).toBeVisible();
        fireEvent.click(dialog.getByRole("button", { name: "Send invitation" }));
        expect(request).toHaveBeenCalledTimes(1);
        confirmChange("Send invitation");
        await screen.findByText("Invitation sent.");
        expectPost("/admin/staff", { ...confirmation, name: "Pat Smith", email: "pat@example.test", job_role: "admin" });
        expect(screen.queryByRole("dialog")).toBeNull();
        expect(request).toHaveBeenCalledTimes(3);
    });

    it.each([
        ["active", "Change role"], ["unassigned", "Assign role"], ["disabled", "Restore access"],
    ] as const)("updates the role for %s staff separately from email activation", async (status, submit) => {
        const dialog = await manage({ ...colleague, status, job_role: status === "active" ? "admin" : null });
        request.mockResolvedValueOnce({ message: "Role updated." }).mockResolvedValueOnce(directory());
        fireEvent.change(dialog.getByRole("combobox", { name: "Role" }), { target: { value: "super_admin" } });
        expect(dialog.getByText(/Full admin access/)).toBeInTheDocument();
        confirmChange(submit);
        await screen.findByText("Role updated.");
        expectPost("/admin/staff/2/assign", { ...confirmation, job_role: "super_admin" });
        expect(request).toHaveBeenCalledTimes(3);
    });

    it.each([
        ["pending", "activate", "Resend activation email"],
        ["invited", "activate", "Resend invitation"],
        ["active", "recover", "Reset authenticator"],
        ["active", "disable", "Disable access"],
    ] as const)("supports %s staff action %s with no implicit role change", async (status, action, label) => {
        const dialog = await manage({ ...colleague, status, activation_pending: true });
        request.mockResolvedValueOnce({ message: "Change confirmed." }).mockResolvedValueOnce(directory());
        fireEvent.change(dialog.getByRole("combobox", { name: "Action" }), { target: { value: action } });
        if (action === "recover") expect(dialog.getByText(/second trusted channel/)).toBeInTheDocument();
        confirmChange(label);
        await screen.findByText("Change confirmed.");
        expectPost(`/admin/staff/2/${action}`, confirmation);
    });

    it("clears the password on failure and requires new confirmation after changing the action", async () => {
        const dialog = await manage(colleague);
        request.mockRejectedValueOnce(new ApiError("Incorrect password.", 422, "current_password"));
        const action = dialog.getByRole("combobox", { name: "Action" });
        fireEvent.change(action, { target: { value: "recover" } });
        confirmChange("Reset authenticator");
        expect(await dialog.findByRole("alert")).toHaveTextContent("Incorrect password.");
        expect(dialog.getByLabelText("Your Super Admin password")).toHaveValue("");
        fireEvent.change(action, { target: { value: "disable" } });
        expect(dialog.getByRole("checkbox")).not.toBeChecked();
        expect(dialog.queryByRole("alert")).toBeNull();
    });

    it("blocks changes when the directory is unavailable and supports retry", async () => {
        request.mockRejectedValueOnce(new Error("Offline")).mockResolvedValueOnce(directory());
        render(<StaffAccess />);
        await screen.findByRole("alert");
        expect(screen.getByRole("button", { name: "Invite staff" })).toBeDisabled();
        fireEvent.click(screen.getByRole("button", { name: "Try again" }));
        await screen.findByText("sam@example.test");
    });
});
