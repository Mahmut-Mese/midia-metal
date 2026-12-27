import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { apiFetch } from "@/lib/api";
import AdminProducts from "@/pages-react/admin/AdminProducts";
import { repeatedRowCount } from "./RepeatedOptions";

vi.mock("@/lib/api", () => ({ apiFetch: vi.fn() }));
vi.mock("@/components/admin/ImageUpload", () => ({ default: () => null }));
vi.mock("@/components/admin/RichTextEditor", () => ({ default: () => null }));
afterEach(cleanup);

const row = { option: "Size", value: "Standard", stock: 5, price: "£12.50", shipping_weight_kg: 2 };
it("does not consolidate conflicting, partially repeated or already enrolled options", () => {
    expect(repeatedRowCount([row, row, { ...row, shipping_weight_kg: 3 }])).toBe(0);
    expect(repeatedRowCount([row, { ...row, stock: 4 }])).toBe(0);
    expect(repeatedRowCount([row, { ...row, price: "12.50" }])).toBe(0);
    expect(repeatedRowCount(Array(2).fill({ ...row, item_id: "existing" }))).toBe(0);
    expect(repeatedRowCount([row])).toBe(0);
});

it("only sends one unchanged count after an explicit confirmation and the usual Save Product", async () => {
    const product = {
        id: 33, name: "Small filter", product_code: "SF", price: "£12.50", active: true, inventory_version: 0,
        inventory_review: "Review these options.", variants: [row, row, row], channel_items: [],
    };
    const mock = vi.mocked(apiFetch).mockImplementation(async (url, options) => {
        if (url === "/v1/settings" || url === "/admin/product-category-list") return [];
        return options?.method === "PUT" ? product : { data: [product] };
    });
    render(<AdminProducts />);
    fireEvent.click(await screen.findByRole("button", { name: "Edit Small filter" }));
    const save = () => mock.mock.calls.find(([, options]) => options?.method === "PUT");
    expect(screen.getByText(/Stock stays at 5/)).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: /Confirm one item/ }));
    expect(screen.getByText(/One row remains/)).toBeVisible();
    expect(save()).toBeUndefined();
    fireEvent.click(screen.getByRole("button", { name: "Save Product" }));
    await waitFor(() => expect(save()).toBeDefined());
    const sent = JSON.parse(save()![1]!.body as string);
    expect(sent.variants).toHaveLength(1);
    expect(sent.variants[0]).toMatchObject(row);
    expect(sent.inventory_version).toBe(0);
});
