import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { apiFetch } from "@/lib/api";
import { estimateProfit, preparationChanges } from "@/lib/channelPreparation";
import AdminProducts from "@/pages-react/admin/AdminProducts";

vi.mock("@/lib/api", () => ({ apiFetch: vi.fn() }));
vi.mock("@/components/admin/ImageUpload", () => ({ default: () => null }));
vi.mock("@/components/admin/RichTextEditor", () => ({ default: () => null }));
const fetchMock = vi.mocked(apiFetch);
afterEach(cleanup);

const item = {
    item_id: "first", sku: "FILTER-A", size: "A", website_price_pence: 12000,
    drafts: [{ channel: "amazon-uk", price_override_pence: null }], issues: [],
    readiness: { "amazon-uk": ["Check the category."] },
    matches: { "amazon-uk": [
        { listing_id: "A1", sku: "FILTER-A", title: "Example filter" },
        { listing_id: "A2", sku: "FILTER-A", title: "Conflicting filter", conflict: true },
    ] },
    reserved: { amazon_allocated: 0, ebay_allocated: 0 }, approved: [],
    preparation: { amazon_allocated: 2, ebay_allocated: 0, unit_cost_pence: 2000, manufacturer: "Example" },
};
const product = {
    id: 83, product_code: "FILTER", name: "Filters", price: "£120.00", active: true, track_stock: true,
    variant_mode: "combination", variant_options: ["Finish"], inventory_version: 6,
    variants: [
        { item_id: "first", attributes: { Finish: "A" }, stock: 10, safety_stock: 1, held_stock: 2, allocated_stock: 0, price: "120" },
        { item_id: "second", attributes: { Finish: "B" }, stock: 40, price: "140" },
    ],
    channel_items: [item, { ...item, item_id: "second", sku: "FILTER-B", size: "B", drafts: [], preparation: {} }],
};

async function open(tracking = true, linked = false) {
    const channel_items = linked ? [{ ...item, preparation: {
        ...item.preparation, amazon_match: "link", amazon_listing_id: "A1",
    } }] : product.channel_items;
    fetchMock.mockReset().mockImplementation(async (url, options) => {
        if (url === "/v1/settings" || url === "/admin/product-category-list") return [];
        if (options?.method === "PUT") return product;
        return { data: [{ ...product, track_stock: tracking, channel_items }] };
    });
    render(<AdminProducts />);
    fireEvent.click(await screen.findByRole("button", { name: "Edit Filters" }));
}
async function save() {
    fireEvent.click(screen.getByRole("button", { name: "Save Product" }));
    const request = () => fetchMock.mock.calls.find(([, options]) => options?.method === "PUT");
    await waitFor(() => expect(request()).toBeDefined());
    return JSON.parse(request()[1].body as string);
}
const change = (label: string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });

it("plans the selected size without reducing website stock, and saves only product edits and the explicit link", async () => {
    await open();
    fireEvent.click(screen.getByText(/Readiness · Last saved/));
    expect(screen.getByText("Check the category.")).toBeVisible();
    fireEvent.click(screen.getByText(/Stock allocation/));
    expect(screen.getByText("Website & Google · 7")).toBeVisible();
    change("Amazon UK units", "9");
    expect(screen.getByText(/Short by 2 units/)).toBeVisible();
    change("Amazon UK units", "4");
    fireEvent.click(screen.getByText("Stock details"));
    expect(screen.getByText("Available 7")).toBeVisible();
    fireEvent.click(screen.getByText(/Marketplace details/));
    expect(screen.getByText("Suggested · A1")).toBeVisible();
    expect(screen.getByText("Prepare a new listing")).toBeDisabled();
    expect(screen.getByText(/GTIN conflict A2/)).toBeDisabled();
    expect(screen.getByText(/SKU matches but the GTIN differs/)).toBeVisible();
    change("Amazon UK listing decision", "link:A1");
    expect(screen.getByText("Link on save · A1")).toBeVisible();
    change("Product or size", "second");
    expect(screen.queryByLabelText("Amazon UK units")).toBeNull();
    change("Brand", "Test");
    change("Product or size", "first");
    expect(screen.getByLabelText("Amazon UK units")).toHaveValue("4");
    const body = await save();
    expect(body.inventory_version).toBe(6);
    expect(body).not.toHaveProperty("channel_items");
    expect(body.preparation_changes).toEqual([
        { item_id: "first", amazon_allocated: 4, amazon_match: "link", amazon_listing_id: "A1" },
        { item_id: "second", brand: "Test" },
    ]);
});

it("allows explicit unlinking after draft removal and shows Google's shared stock", async () => {
    await open(true, true);
    fireEvent.click(screen.getByRole("checkbox", { name: "Amazon UK" }));
    fireEvent.click(screen.getByRole("checkbox", { name: /Google Shopping/ }));
    expect(screen.getByText("Website and Google share 7 available units.")).toBeVisible();
    fireEvent.click(screen.getByText(/Marketplace details/));
    expect(screen.getByText(/This link stays on file/)).toBeVisible();
    change("Amazon UK listing decision", "unreviewed");
    expect(screen.getByText(/Saving removes the local link/)).toBeVisible();
    expect((await save()).preparation_changes).toEqual([{
        item_id: "first", amazon_allocated: 0, amazon_match: "unreviewed", amazon_listing_id: null,
    }]);
});

it("calculates margin only with all costs, preserves explicit zeros and releases a removed draft", async () => {
    await open();
    fireEvent.click(screen.getByText("Costs and estimated profit"));
    change("Packaging (£)", "0");
    change("Shipping cost (£)", "5.00");
    expect(screen.queryByText(/Estimated profit £/)).toBeNull();
    change("Amazon UK fee (%)", "12.50");
    expect(screen.getByText("Estimated profit £60.00 · Margin 60.0%")).toBeVisible();
    change("Amazon UK price in pounds", "60");
    expect(screen.getByText("Estimated profit £17.50 · Margin 35.0%")).toBeVisible();
    fireEvent.click(screen.getByRole("checkbox", { name: "Amazon UK" }));
    expect(screen.getByText(/release previously allocated/)).toBeVisible();
    const body = await save();
    expect(body.channel_changes).toEqual([{ item_id: "first", channel: "amazon-uk", selected: false }]);
    expect(body.preparation_changes).toEqual([{ item_id: "first", amazon_allocated: 0,
        packaging_pence: 0, shipping_cost_pence: 500, amazon_fee_bps: 1250 }]);
});

it("prevents allocating to untracked and externally managed drafts", async () => {
    await open(false);
    fireEvent.click(screen.getByRole("checkbox", { name: "eBay UK" }));
    expect(screen.getByLabelText("eBay UK units")).toBeDisabled();
    change("Amazon UK listing decision", "external");
    expect(screen.getByLabelText("Amazon UK units")).toBeDisabled();
    expect(screen.getByLabelText("Amazon UK units")).toHaveValue("0");
});

it("rejects invalid precision, percentage and unit count and never assumes unknown costs", () => {
    for (const edit of [{ unit_cost_pence: "2.345" }, { amazon_fee_bps: "100.01" }, { ebay_allocated: "1.5" }]) {
        expect(() => preparationChanges([item], { first: edit })).toThrow(/FILTER-A/);
    }
    expect(estimateProfit(12000, "ebay", item, { packaging_pence: "0", ebay_fee_bps: "0" })).toBeNull();
    expect(preparationChanges([item], { first: { unit_cost_pence: "" } })).toEqual([{ item_id: "first", unit_cost_pence: null }]);
});
