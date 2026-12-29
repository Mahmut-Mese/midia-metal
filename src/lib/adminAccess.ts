import type { AdminUser } from "@/types/api";

export type AdminJobRole = NonNullable<AdminUser["job_role"]>;

// The API enforces permissions independently. Keep restricted roles on an explicit
// list so new admin screens cannot appear in their menus by accident.
const pages: Record<Exclude<AdminJobRole, "manager">, readonly string[]> = {
    catalogue: ["/admin/products", "/admin/product-categories", "/admin/sales-channels"],
    fulfilment: ["/admin/orders"],
    content: ["/admin/blog", "/admin/services", "/admin/faq", "/admin/hero-slides"],
};

export function assignedRole(value: unknown): AdminJobRole | null {
    return value === "manager" || value === "catalogue" || value === "fulfilment" || value === "content" ? value : null;
}

export function canVisit(role: AdminJobRole, path: string): boolean {
    return role === "manager" || pages[role].includes(path);
}

export function adminHome(role: AdminJobRole): string {
    return role === "manager" ? "/admin" : pages[role][0];
}
