import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { afterEach, expect, it, vi } from "vitest";
import { apiFetch } from "@/lib/api";
import { preparationChanges } from "@/lib/channelPreparation";
import { unpackDraft } from "@/lib/productPublication";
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
    variant_mode: "combination", variant_options: ["Size", "Finish"], inventory_version: 6,
    variants: [
        { item_id: "first", attributes: { Size: "Large", Finish: "A" }, stock: 10, safety_stock: 1, held_stock: 2, allocated_stock: 0, price: "120" },
        { item_id: "second", attributes: { Size: "Small", Finish: "B" }, stock: 40, price: "140" },
    ],
    channel_items: [item, { ...item, item_id: "second", sku: "FILTER-B", size: "B", drafts: [], preparation: {} }],
};

async function open(tracking = true, linked = false, override = {}) {
    const channel_items = linked ? [{ ...item, preparation: {
        ...item.preparation, amazon_match: "link", amazon_listing_id: "A1",
    } }] : product.channel_items;
    fetchMock.mockReset().mockImplementation(async (url, options) => {
        if (url === "/v1/settings" || url === "/admin/product-category-list") return [];
        if (url === "/admin/sales-channels/ebay-uk/categories") return { stale: false, categories: [
            { name: "Industrial", children: [{ id: "12345", name: "Industrial Fans" }] },
            { id: "45678", name: "Household Fans" },
        ] };
        if (options?.method === "PUT") return product;
        return { data: [{ ...product, track_stock: tracking, channel_items, ...override }] };
    });
    render(<QueryClientProvider client={new QueryClient()}><AdminProducts /></QueryClientProvider>);
    fireEvent.click(await screen.findByRole("button", { name: "Edit Filters" }));
}
async function save() {
    fireEvent.click(screen.getByText("Save Product", { selector: "button" }));
    const request = () => fetchMock.mock.calls.find(([, options]) => options?.method === "PUT");
    await waitFor(() => expect(request()).toBeDefined());
    return JSON.parse(request()[1].body as string);
}
const change = (label: string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });

function toggle(channel: string) {
    fireEvent.click(screen.getByLabelText(channel + " for all sizes"));
}

async function showDetails() {
    const summary = screen.getByText("Marketplace details and listing matches", { selector: "summary" });
    const details = summary.closest("details")!;
    expect(details).toHaveAttribute("open");
    const fields = within(details);
    await fields.findByLabelText(/^Brand/);
    return fields;
}

function remove(sku: string) {
    fireEvent.click(screen.getByLabelText("Delete " + sku, { selector: "button" }));
    fireEvent.click(within(screen.getByLabelText("Confirm deletion")).getByRole("button", { name: "Delete" }));
}

function changeDimensions(sku: string) {
    const shipping = within(screen.getByRole("group", { name: "Shipping for " + sku }));
    for (const dimension of ["Length (cm)", "Width (cm)", "Height (cm)"])
        fireEvent.change(shipping.getByLabelText(dimension), { target: { value: "15" } });
}

it("browses Amazon categories for one size and keeps Google automatic", async () => {
    await open();
    toggle("Google Shopping");
    toggle("Google Ads");
    expect(screen.getByLabelText("Google Shopping for all sizes")).toBeChecked();
    expect(screen.getByLabelText("Google Ads for all sizes")).toBeChecked();
    await showDetails();
    const details = within(screen.getByLabelText("Marketplace details for FILTER-A"));
    expect(details.getByText(/Google automatically assigns a category/)).toBeVisible();
    fireEvent.click(details.getByRole("button", { name: /Amazon UK category/ }));
    const chooser = within(screen.getByRole("dialog", { name: "Choose an Amazon UK category" }));
    fireEvent.click(chooser.getByRole("button", { name: "Kitchen extraction & filters" }));
    fireEvent.click(chooser.getByRole("button", { name: /Cooker hood filters/ }));
    expect(details.getByRole("button", { name: /Amazon UK category Cooker hood filters/ })).toBeVisible();
    const saved = await save();
    expect(saved.channel_changes).toEqual([
        { item_id: "first", channel: "google-shopping", selected: true },
        { item_id: "second", channel: "google-shopping", selected: true },
        { item_id: "first", channel: "google-ads", selected: true },
        { item_id: "second", channel: "google-ads", selected: true },
    ]);
    expect(saved.preparation_changes).toEqual([{ item_id: "first", amazon_category: "1350624031" }]);
    expect(fetchMock.mock.calls.some(([url]) => url.includes("/categories"))).toBe(false);
});

it("shows the eBay category for the first size immediately and keeps marketplace price and stock controls out of the form", async () => {
    await open();
    toggle("eBay UK");
    const overview = within(screen.getByRole("region", { name: "Sales channels" }));
    expect(overview.getByRole("checkbox", { name: "eBay UK for all sizes" })).toBeChecked();
    const first = within(overview.getByLabelText("Marketplace details for FILTER-A"));
    expect(first.getByRole("button", { name: /eBay UK category Search or browse categories/ })).toBeVisible();
    expect(overview.queryByText("Marketplace prices and stock")).toBeNull();
    expect(overview.queryByText("Bulk edits by marketplace")).toBeNull();
    expect(screen.queryByLabelText(/(Amazon|eBay) UK (price in pounds|stock)/)).toBeNull();
    expect(screen.getByLabelText("Website price in pounds for FILTER-A")).toBeVisible();
    expect(screen.getByLabelText("Physical stock for FILTER-A")).toBeVisible();
});

it("reopens marketplace details when selecting eBay after collapsing them", async () => {
    await open();
    const heading = screen.getByText("Marketplace details and listing matches");
    const section = heading.closest("details")!;
    expect(section.open).toBe(true);
    const row = screen.getByLabelText("Marketplace details for FILTER-A");
    fireEvent.click(row.querySelector("summary")!);
    fireEvent(row, new Event("toggle"));
    expect(row).not.toHaveAttribute("open");
    fireEvent.click(heading);
    fireEvent(section, new Event("toggle"));
    expect(section.open).toBe(false);
    toggle("eBay UK");
    expect(section.open).toBe(true);
    expect(within(section).getByRole("button", { name: /eBay UK category Search or browse categories/ })).toBeVisible();
});

it("shows the category for a saved eBay size even when it is not the first row", async () => {
    await open(true, false, { channel_items: [
        item, { ...product.channel_items[1], drafts: [{ channel: "ebay-uk", price_override_pence: null }] },
    ] });
    const row = screen.getByLabelText("Marketplace details for FILTER-B");
    expect(within(row).getByRole("button", { name: /eBay UK category/ })).toBeVisible();
});

it("saves parcel details and physical stock on a single product without creating a size", async () => {
    await open(false, false, {
        variant_mode: "legacy", item_id: "first", variants: [], stock_quantity: 22,
        channel_items: [{ ...item, stock_limits: { amazon: null, ebay: null } }],
    });
    const tracking = screen.getByRole("checkbox", { name: "Track Stock" });
    expect(tracking).not.toBeChecked();
    fireEvent.click(tracking);
    expect(screen.getByLabelText("Physical stock for FILTER-A")).toHaveValue(22);
    change("Physical stock for FILTER-A", "8");
    const shipping = within(screen.getByRole("group", { name: "Shipping for FILTER-A" }));
    fireEvent.change(shipping.getByLabelText("Weight (kg)"), { target: { value: "1.25" } });
    fireEvent.click(shipping.getByLabelText("Own parcel for FILTER-A"));
    const saved = await save();
    expect(saved).toMatchObject({ item_id: "first", track_stock: true, variants: [], shipping_weight_kg: 1.25, ships_separately: true });
    expect(Number(saved.stock_quantity)).toBe(8);
    expect(saved).not.toHaveProperty("preparation_changes");
});

it("restores an explicit All and an explicit pause from a private product draft", () => {
    const { edits } = unpackDraft({ token: "draft", inventory_version: 1,
        fields: { preparation_changes: [{ item_id: "first", amazon_allocated: null, ebay_allocated: 0 }] } });
    expect(edits.first).toEqual({ amazon_allocated: "all", ebay_allocated: "0" });
});

it("preserves saved marketplace prices and stock limits when choosing an eBay category", async () => {
    await open(true, false, {
        variant_mode: "legacy", item_id: "first", variants: [], stock_quantity: 8,
        channel_items: [{ ...item, stock_limits: { amazon: 10, ebay: 2 }, drafts: [
            { channel: "ebay-uk", price_override_pence: 12500 }, { channel: "amazon-uk", price_override_pence: 13995 },
        ] }],
    });
    const picker = screen.getByRole("button", { name: /eBay UK category Search or browse categories/ });
    expect(picker).toBeVisible();
    fireEvent.click(picker);
    const chooser = within(screen.getByRole("dialog", { name: /eBay UK category/ }));
    fireEvent.click(await chooser.findByRole("button", { name: /Household Fans/ }));
    change("Physical stock for FILTER-A", "4");
    change("Website price in pounds for FILTER-A", "110");
    const saved = await save();
    expect(saved).not.toHaveProperty("channel_changes");
    expect(saved.preparation_changes).toEqual([{ item_id: "first", ebay_category: "45678" }]);
    expect(saved.price).toBe("£110.00");
    expect(Number(saved.stock_quantity)).toBe(4);
});

it("copies current specifications into an eBay draft while saving independent edits and an inherited website price", async () => {
    await open(false, false, {
        price: "£720.00", variant_mode: "legacy", item_id: "first", variants: [], specifications: { Manufacturer: "Fläkt Woods", MPN: "ABC" },
        channel_items: [{ ...item, drafts: [], preparation: {}, website_price_pence: 72000 }],
    });
    toggle("eBay UK");
    change("Website price in pounds for FILTER-A", "730");
    const details = await showDetails();
    expect(screen.getByLabelText("Manufacturer")).toHaveValue("Fläkt Woods");
    expect(screen.getByLabelText("Brand")).toHaveValue("Fläkt Woods");
    expect(screen.getByText(/From manufacturer/)).toBeVisible();
    expect(screen.getByLabelText("Manufacturer part number (MPN) (optional)")).toHaveValue("ABC");
    change("Brand", "Fan brand");
    change("Specification 1 value", "Revised manufacturer");
    expect(screen.getByLabelText("Manufacturer")).toHaveValue("Revised manufacturer");
    expect(screen.getByLabelText("Brand")).toHaveValue("Fan brand");
    change("New specification name", "eBay UK category ID");
    change("New specification value", "45678");
    fireEvent.click(await details.findByRole("button", { name: /eBay UK category Household Fans/ }, { timeout: 5000 }));
    change("Search eBay UK categories", "fan");
    const chooser = within(screen.getByRole("dialog", { name: /eBay UK category/ }));
    fireEvent.click(chooser.getByRole("button", { name: /Industrial Fans/ }));
    expect(details.getByRole("button", { name: /eBay UK category Industrial Fans/ })).toBeVisible();
    expect(details.getByRole("button", { name: "Use 45678 from specifications" })).toBeVisible();
    const saved = await save();
    expect(saved.price).toBe("£730.00");
    expect(saved.variants).toEqual([]);
    expect(saved.specifications).toEqual({ Manufacturer: "Revised manufacturer", MPN: "ABC", "eBay UK category ID": "45678" });
    expect(saved.channel_changes).toEqual([{ item_id: "first", channel: "ebay-uk", selected: true, price_override_pence: null }]);
    expect(saved.preparation_changes).toEqual([{ item_id: "first", brand: "Fan brand",
        manufacturer: "Revised manufacturer", mpn: "ABC", ebay_category: "12345" }]);
});

it("preserves an existing override and stock cap when enabling eBay for another size", async () => {
    await open(true, false, {
        channel_items: [
            { ...item, drafts: [{ channel: "ebay-uk", price_override_pence: 12500 }], stock_limits: { ebay: 3 } },
            { ...product.channel_items[1], stock_limits: { ebay: null } },
        ],
    });
    expect(screen.getByLabelText("eBay UK for all sizes")).toBePartiallyChecked();
    toggle("eBay UK");
    const body = await save();
    expect(body.channel_changes).toEqual([{ item_id: "second", channel: "ebay-uk", selected: true, price_override_pence: null }]);
    expect(body).not.toHaveProperty("preparation_changes");
});

it("changes optional labels with Google, eBay and Amazon listing requirements", async () => {
    await open(true, false, { channel_items: [{ ...item, drafts: [], matches: {}, preparation: {} }] });
    toggle("Google Shopping");
    await showDetails();
    expect(screen.getByLabelText("Manufacturer (optional)")).toBeEnabled();
    expect(screen.getByLabelText("Brand")).toBeEnabled();
    toggle("eBay UK");
    expect(screen.getByLabelText("Manufacturer")).toBeEnabled();
    change("eBay UK listing decision", "new");
    change("GTIN exemption reference (optional with a GTIN)", "Confirmed by supplier");
    expect(screen.getByLabelText("Manufacturer part number (MPN)")).toBeEnabled();
    change("GTIN (barcode number) (optional)", "036000291452");
    expect(screen.getByLabelText("Manufacturer part number (MPN) (optional)")).toBeEnabled();
    toggle("Amazon UK");
    change("Amazon UK listing decision", "new");
    expect(screen.getByLabelText("GTIN (barcode number)")).toBeEnabled();
    expect(screen.getByLabelText("GTIN exemption reference (optional)")).toBeEnabled();
});

it("plans the selected size without reducing website stock, and saves only product edits and the explicit link", async () => {
    await open();
    fireEvent.click(screen.getByText(/Readiness · Last saved/));
    expect(screen.getByText("Check the category.")).toBeVisible();
    expect(screen.getByLabelText("Physical stock for FILTER-A")).toHaveValue(10);
    change("Physical stock for FILTER-A", "3");
    expect(screen.getByText(/Short by 2 units/)).toBeVisible();
    change("Physical stock for FILTER-A", "10");
    expect(screen.queryByText(/Short by/)).toBeNull();
    expect(screen.queryByText("Stock details")).toBeNull();
    expect(screen.getByLabelText("Physical stock for FILTER-A")).toHaveValue(10);
    await showDetails();
    expect(screen.getByText("Suggested · A1")).toBeVisible();
    expect(screen.getByText("Prepare a new listing")).toBeDisabled();
    expect(screen.getByText(/GTIN conflict A2/)).toBeDisabled();
    expect(screen.getByText(/SKU matches but the GTIN differs/)).toBeVisible();
    change("Amazon UK listing decision", "link:A1");
    expect(screen.getByText("Link on save · A1")).toBeVisible();
    const second = screen.getByLabelText("Marketplace details for FILTER-B");
    fireEvent.click(second.querySelector("summary")!);
    expect(screen.queryByLabelText("Amazon UK stock for FILTER-B")).toBeNull();
    fireEvent.change(await within(second).findByLabelText("Brand (optional)"), { target: { value: "Test" } });
    expect(screen.getByLabelText("Physical stock for FILTER-A")).toHaveValue(10);
    const body = await save();
    expect(body.inventory_version).toBe(6);
    expect(body).not.toHaveProperty("channel_items");
    expect(body.preparation_changes).toEqual([
        { item_id: "first", amazon_match: "link", amazon_listing_id: "A1" },
        { item_id: "second", brand: "Test" },
    ]);
});

it("allows explicit unlinking after draft removal without adding Google stock controls", async () => {
    await open(true, true);
    toggle("Amazon UK");
    toggle("Google Shopping");
    expect(screen.getByLabelText("Physical stock for FILTER-A")).toHaveValue(10);
    expect(screen.queryByLabelText(/Google Shopping (price|stock)/)).toBeNull();
    await showDetails();
    expect(screen.getByText(/This link stays on file/)).toBeVisible();
    change("Amazon UK listing decision", "unreviewed");
    expect(screen.getByText(/Saving removes the local link/)).toBeVisible();
    expect((await save()).preparation_changes).toEqual([{
        item_id: "first", amazon_allocated: 0, amazon_match: "unreviewed", amazon_listing_id: null,
    }]);
});

it("keeps costs and profit estimates out of marketplace details and saved changes", async () => {
    await open(true, false, { specifications: {
        "Packaging (£)": "2", "Shipping cost (£)": "5", "Amazon UK fee (%)": "12.5", "eBay fee (%)": "10",
    } });
    toggle("eBay UK");
    expect(screen.queryByText(/estimated profit/i)).toBeNull();
    expect(screen.queryAllByLabelText(/Unit cost|Packaging|Shipping cost|UK fee/i)).toHaveLength(0);
    const body = await save();
    expect(body).not.toHaveProperty("preparation_changes");
});

it("releases the allocation when removing a marketplace draft", async () => {
    await open();
    expect(screen.getByLabelText("Amazon UK for all sizes")).toBePartiallyChecked();
    toggle("Amazon UK");
    expect(screen.getByLabelText("Amazon UK for all sizes")).toBeChecked();
    toggle("Amazon UK");
    expect(screen.getByText(/release previously allocated/)).toBeVisible();
    const body = await save();
    expect(body.channel_changes).toEqual(expect.arrayContaining([
        { item_id: "first", channel: "amazon-uk", selected: false },
        { item_id: "second", channel: "amazon-uk", selected: false },
    ]));
    expect(body.preparation_changes).toEqual([{ item_id: "first", amazon_allocated: 0 }]);
});

it("clears the dedicated allocation when an untracked listing moves to the seller portal", async () => {
    await open(false);
    toggle("eBay UK");
    await showDetails();
    change("Amazon UK listing decision", "external");
    expect(screen.queryByLabelText("Amazon UK stock for FILTER-A")).toBeNull();
    expect(screen.queryByLabelText("Amazon UK price in pounds for FILTER-A")).toBeNull();
    expect(screen.getByText("Managed separately. No stock allocated here.")).toBeVisible();
    expect((await save()).preparation_changes).toContainEqual(expect.objectContaining({
        item_id: "first", amazon_match: "external", amazon_allocated: 0,
    }));
});

it("preserves explicit costs from older drafts and validates stock and precision", () => {
    for (const edit of [{ unit_cost_pence: "2.345" }, { amazon_fee_bps: "100.01" }, { ebay_allocated: "1.5" }]) {
        expect(() => preparationChanges([item], { first: edit })).toThrow(/FILTER-A/);
    }
    const fields = { preparation_changes: [{ item_id: "first", packaging_pence: 0, shipping_cost_pence: 500, amazon_fee_bps: 1250 }] };
    const { edits } = unpackDraft({ token: "draft", inventory_version: 1, fields });
    expect(preparationChanges([item], edits)).toEqual(fields.preparation_changes);
    expect(preparationChanges([item], { first: { unit_cost_pence: "" } })).toEqual([{ item_id: "first", unit_cost_pence: null }]);
});

it("prevents changes to a channel with only approved and externally managed sizes", async () => {
    const shared = { ...item, stock_limits: { amazon: null, ebay: null }, approved: ["amazon"] };
    const other = { ...shared, item_id: "second", sku: "FILTER-B", approved: [], preparation: { amazon_match: "external" } };
    await open(true, false, { channel_items: [shared, other] });
    expect(screen.getByLabelText("Amazon UK for all sizes")).toBeChecked();
    expect(screen.getByLabelText("Amazon UK for all sizes")).toBeDisabled();
    expect(await save()).not.toHaveProperty("channel_changes");
});

it("toggles editable sizes from the top while keeping approved listings and other channels", async () => {
    const approved = { ...item, approved: ["amazon"] };
    await open(true, false, { channel_items: [approved, product.channel_items[1]] });
    const all = screen.getByLabelText("Amazon UK for all sizes");
    expect(all).toBePartiallyChecked();
    fireEvent.click(all);
    expect(all).toBeChecked();
    const second = screen.getByLabelText("Marketplace details for FILTER-B");
    fireEvent.click(second.querySelector("summary")!);
    expect(await within(second).findByLabelText("Amazon UK listing decision")).toBeVisible();
    fireEvent.click(screen.getByLabelText("Google Ads for all sizes"));
    fireEvent.click(all);
    expect(all).toBePartiallyChecked();
    expect(within(screen.getByLabelText("Marketplace details for FILTER-A")).getByLabelText("Amazon UK listing decision")).toBeVisible();
    expect(within(second).queryByLabelText("Amazon UK listing decision")).toBeNull();
    expect(screen.getByLabelText("Google Ads for all sizes")).toBeChecked();
    const body = await save();
    expect(body.channel_changes).toEqual([
        { item_id: "second", channel: "amazon-uk", selected: false },
        { item_id: "first", channel: "google-ads", selected: true },
        { item_id: "second", channel: "google-ads", selected: true },
    ]);
});

it("clears limits and dedicated allocations together when unchecking a whole channel", async () => {
    const shared = { ...item, item_id: "second", sku: "FILTER-B", stock_limits: { amazon: 3 }, preparation: {} };
    await open(true, false, { channel_items: [item, shared] });
    const all = screen.getByLabelText("Amazon UK for all sizes");
    expect(all).toBeChecked();
    fireEvent.click(all);
    expect(all).not.toBeChecked();
    expect(screen.queryByLabelText(/Amazon UK stock for/)).toBeNull();
    const body = await save();
    expect(body.channel_changes).toEqual([
        { item_id: "first", channel: "amazon-uk", selected: false },
        { item_id: "second", channel: "amazon-uk", selected: false },
    ]);
    expect(body.preparation_changes).toEqual([
        { item_id: "first", amazon_allocated: 0 },
        { item_id: "second", amazon_allocated: null },
    ]);
});

it("clones channel selections with the new size’s own price and shared stock, leaving existing overrides alone", async () => {
    const source = { ...item, approved: ["amazon"], stock_limits: { amazon: 2, ebay: 1 },
        drafts: [{ channel: "amazon-uk", price_override_pence: 13125 }] };
    await open(true, false, { channel_items: [source, product.channel_items[1]] });
    toggle("eBay UK");
    change("Physical stock for FILTER-A", "11");
    toggle("Google Ads");
    fireEvent.click(screen.getAllByLabelText("Clone", { selector: "button" })[0]);

    expect(screen.getByLabelText("Google Ads for all sizes")).toBeChecked();
    expect(screen.getByLabelText("eBay UK for all sizes")).toBeChecked();
    expect(screen.getByLabelText("Physical stock for Row 2")).toHaveValue(0);
    change("Website price in pounds for Row 2", "99");
    expect(screen.getByLabelText("Website price in pounds for FILTER-A")).toHaveValue("120");
    changeDimensions("Row 2");
    const body = await save();
    expect(body.variants[1]).toMatchObject({ attributes: { Finish: "A" }, shipping_length_cm: 15, stock: 0, safety_stock: 0 });
    expect(body.variants[1]).not.toHaveProperty("item_id");
    expect(body.variants[1]).not.toHaveProperty("client_key");
    expect(body.channel_changes).toEqual(expect.arrayContaining([
        { item_id: "first", channel: "ebay-uk", selected: true, price_override_pence: null },
        { item_id: "second", channel: "ebay-uk", selected: true, price_override_pence: null },
        { variant_index: 1, channel: "amazon-uk", selected: true, price_override_pence: null },
        { variant_index: 1, channel: "ebay-uk", selected: true, price_override_pence: null },
        { variant_index: 1, channel: "google-ads", selected: true },
    ]));
    expect(body.channel_changes).not.toContainEqual(expect.objectContaining({ item_id: "first", channel: "amazon-uk" }));
    expect(body.preparation_changes).toEqual([expect.objectContaining({ variant_index: 1, amazon_allocated: null, ebay_allocated: null })]);
});

it("discards the choices for a removed saved size and a removed clone", async () => {
    await open(true, false, {
        channel_items: product.channel_items.map(row => ({ ...row, stock_limits: { amazon: null, ebay: null } })),
    });
    toggle("eBay UK");
    const second = screen.getByLabelText("Marketplace details for FILTER-B");
    fireEvent.click(second.querySelector("summary")!);
    fireEvent.change(await within(second).findByLabelText("Brand"), { target: { value: "Removed" } });
    change("Physical stock for FILTER-B", "0");
    remove("FILTER-B");
    expect(screen.queryByLabelText("Marketplace details for FILTER-B")).toBeNull();
    expect(screen.getByLabelText("eBay UK for all sizes")).toBeChecked();
    fireEvent.click(screen.getByLabelText("Clone", { selector: "button" }));
    expect(screen.getByLabelText("eBay UK for all sizes")).toBeChecked();
    change("Physical stock for Row 2", "5");
    const clone = screen.getByLabelText("Marketplace details for Row 2");
    fireEvent.click(clone.querySelector("summary")!);
    fireEvent.change(await within(clone).findByLabelText("Brand"), { target: { value: "Removed copy" } });
    change("Physical stock for Row 2", "0");
    remove("Row 2");
    expect(screen.queryByLabelText("Marketplace details for Row 2")).toBeNull();
    const body = await save();
    expect(body.channel_changes).toEqual([{ item_id: "first", channel: "ebay-uk", selected: true, price_override_pence: null }]);
    expect(body).not.toHaveProperty("preparation_changes");
    expect(body.variants).toHaveLength(1);
});

it("keeps the right offers when cloning a clone and removing the earlier copy", async () => {
    await open(true, false, {
        channel_items: product.channel_items.map(row => ({ ...row, stock_limits: { amazon: null, ebay: null } })),
    });
    fireEvent.click(screen.getAllByLabelText("Clone", { selector: "button" })[0]);
    const copy = screen.getByLabelText("Marketplace details for Row 2");
    fireEvent.click(copy.querySelector("summary")!);
    const brand = await within(copy).findByLabelText("Brand");
    fireEvent.change(brand, { target: { value: "Second clone" } });
    fireEvent.click(screen.getAllByLabelText("Clone", { selector: "button" })[1]);
    const nextCopy = screen.getByLabelText("Marketplace details for Row 3");
    fireEvent.click(nextCopy.querySelector("summary")!);
    expect(await within(nextCopy).findByLabelText("Brand")).toHaveValue("Second clone");
    fireEvent.change(brand, { target: { value: "First clone" } });
    remove("Row 2");
    expect(within(screen.getByLabelText("Marketplace details for Row 2")).getByLabelText("Brand")).toHaveValue("Second clone");
    changeDimensions("Row 2");
    const body = await save();
    expect(body.channel_changes).toEqual([
        { variant_index: 1, channel: "amazon-uk", selected: true, price_override_pence: null },
    ]);
    expect(body.preparation_changes).toEqual([expect.objectContaining({ variant_index: 1, brand: "Second clone", amazon_allocated: null })]);
});
