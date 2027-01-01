import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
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
    const mock = vi.mocked(apiFetch).mockReset().mockImplementation(async (url, options) => {
        if (url === "/v1/settings" || url === "/admin/product-category-list") return [];
        return options?.method === "PUT" ? product : { data: [product] };
    });
    render(<AdminProducts />);
    fireEvent.click(await screen.findByRole("button", { name: "Edit Small filter" }));
    const save = () => mock.mock.calls.find(([, options]) => options?.method === "PUT");
    expect(screen.getByText(/Stock stays at 5/)).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: /Confirm one item/ }));
    expect(screen.queryByText(/identical options|Review these options|One row remains/)).toBeNull();
    expect(screen.queryByRole("button", { name: /Confirm one item/ })).toBeNull();
    expect(save()).toBeUndefined();
    fireEvent.click(screen.getByRole("button", { name: "Save Product" }));
    await waitFor(() => expect(save()).toBeDefined());
    const sent = JSON.parse(save()![1]!.body as string);
    expect(sent.variants).toHaveLength(1);
    expect(sent.variants[0]).toMatchObject(row);
    expect(sent.inventory_version).toBe(0);
});

const publishedReview = "Rows 1 and 2 have identical options. Check the physical items and correct the rows before assigning SKUs.";
const publishNotice = "Publish this product to assign SKUs and enable sales channels.";

async function openDraft(colors: string[]) {
    const product = {
        id: 151, name: "Sink bowl", product_code: "BOWL-151", price: "£70.00",
        active: true, track_stock: false, inventory_version: 0, channel_items: [],
        inventory_review: publishedReview, variant_mode: "combination", variant_options: null,
        variants: [{ attributes: {}, price: "£70.00" }, { attributes: {}, price: "£70.00" }],
        edit_draft: {
            token: "draft", inventory_version: 0,
            fields: {
                variant_options: ["Size", "color", "material"],
                variants: colors.map(color => ({
                    attributes: { Size: "Small", color, material: "iron" },
                    price: "£70.00", stock: null, shipping_weight_kg: 4,
                    shipping_length_cm: 1, shipping_width_cm: 2, shipping_height_cm: 3,
                })),
            },
        },
    };
    vi.mocked(apiFetch).mockReset().mockImplementation(async url =>
        url === "/admin/products?per_page=500" ? { data: [product], publication_enabled: true } : []);
    render(<AdminProducts />);
    fireEvent.click(await screen.findByRole("button", { name: "Edit Sink bowl" }));
    return within(screen.getByRole("dialog", { name: "Edit Product" }));
}

it("shows only the pending SKU step on a corrected draft of a published product with duplicate rows", async () => {
    const editor = await openDraft(["red"]);
    expect(screen.getByText("Unpublished changes")).toBeInTheDocument();
    expect(screen.queryByText("Review options")).toBeNull();
    expect(screen.queryByTitle(publishedReview)).toBeNull();
    expect(editor.getByText("SKU assigned on publish")).toBeVisible();
    expect(editor.queryByText(/identical options|Review the options and save each sellable size/)).toBeNull();
    expect(editor.getByText(publishNotice)).toBeVisible();
    expect(editor.getByRole("checkbox", { name: "Amazon UK for all sizes" })).toBeDisabled();
});

it("reviews the current draft row numbers again after deletion, undo and dimension edits", async () => {
    const editor = await openDraft(["red", "blue", "blue"]);
    const duplicate = /Rows 2 and 3 have identical options/;
    expect(screen.queryByTitle(publishedReview)).toBeNull();
    expect(editor.queryByText(publishedReview)).toBeNull();
    expect(editor.getByText(duplicate)).toBeVisible();
    expect(editor.queryByText(publishNotice)).toBeNull();
    fireEvent.click(editor.getByRole("button", { name: "Delete Row 3" }));
    fireEvent.click(editor.getByRole("button", { name: "Delete" }));
    expect(editor.queryByText(duplicate)).toBeNull();
    expect(editor.getByText(publishNotice)).toBeVisible();
    fireEvent.click(editor.getByRole("button", { name: "Undo" }));
    expect(editor.getByText(duplicate)).toBeVisible();
    fireEvent.change(editor.getAllByLabelText("Length (cm)")[2], { target: { value: "5" } });
    expect(editor.queryByText(/identical options/)).toBeNull();
    expect(editor.getByText(publishNotice)).toBeVisible();
    expect(vi.mocked(apiFetch).mock.calls.some(([, request]) => request?.method === "PUT")).toBe(false);
});
