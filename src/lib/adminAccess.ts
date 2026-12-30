import type { AdminUser } from "@/types/api";

export type AdminJobRole = NonNullable<AdminUser["job_role"]>;

// The API enforces permissions independently. Only expose reviewed pages to Admins.
const adminPages = [
    "/admin/products", "/admin/product-categories", "/admin/sales-channels",
    "/admin/orders", "/admin/blog", "/admin/services", "/admin/faq", "/admin/hero-slides",
];

export function assignedRole(value: unknown): AdminJobRole | null {
    return value === "super_admin" || value === "admin" ? value : null;
}

export function canVisit(role: AdminJobRole, path: string): boolean {
    return role === "super_admin" || (role === "admin" && adminPages.includes(path));
}

export function adminHome(role: AdminJobRole): string {
    return role === "super_admin" ? "/admin" : "/admin/products";
}
