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

function showOffers() {
    const summary = screen.getByText("Marketplace prices and stock");
    if (!summary.closest("details")!.open) fireEvent.click(summary);
}

function pick(sku: string) {
    const picker = screen.getByLabelText("Product or size") as HTMLSelectElement;
    const option = Array.from(picker.options).find(entry => entry.text.startsWith(sku));
    expect(option).toBeDefined();
    if (picker.value !== option!.value) fireEvent.change(picker, { target: { value: option!.value } });
    return picker;
}

function toggle(sku: string, channel: string) {
    const picker = pick(sku);
    if (picker.options.length === 1) {
        fireEvent.click(screen.getByLabelText(channel + " for all sizes"));
        if (screen.queryByText("Marketplace prices and stock")) showOffers();
    } else {
        showOffers();
        fireEvent.click(screen.getByLabelText(`Offer ${sku} on ${channel}`, { selector: "button" }));
    }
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
    toggle("FILTER-A", "Google Shopping");
    toggle("FILTER-A", "Google Ads");
    pick("FILTER-B");
    expect(screen.getByLabelText("Offer FILTER-B on Google Shopping")).toHaveAttribute("aria-pressed", "false");
    expect(screen.getByLabelText("Offer FILTER-B on Google Ads")).toHaveAttribute("aria-pressed", "false");
    pick("FILTER-A");
    fireEvent.click(screen.getByText(/Marketplace details and listing matches/));
    expect(screen.getByText(/Google automatically assigns a category/)).toBeVisible();
    const details = within(screen.getByText("Marketplace details and listing matches").closest("details")!);
    fireEvent.click(details.getByRole("button", { name: /Amazon UK category/ }));
    const chooser = within(screen.getByRole("dialog", { name: "Choose an Amazon UK category" }));
    fireEvent.click(chooser.getByRole("button", { name: "Kitchen extraction & filters" }));
    fireEvent.click(chooser.getByRole("button", { name: /Cooker hood filters/ }));
    expect(details.getByRole("button", { name: /Amazon UK category Cooker hood filters/ })).toBeVisible();
    const saved = await save();
    expect(saved.channel_changes).toEqual([
        { item_id: "first", channel: "google-shopping", selected: true },
        { item_id: "first", channel: "google-ads", selected: true },
    ]);
    expect(saved.preparation_changes).toEqual([{ item_id: "first", amazon_category: "1350624031" }]);
    expect(fetchMock.mock.calls.some(([url]) => url.includes("/categories"))).toBe(false);
});

it("shares all available stock across both marketplaces and saves a separate cap or All", async () => {
    await open(true, false, { channel_items: [{ ...item, stock_limits: { amazon: null, ebay: null } }] });
    toggle("FILTER-A", "eBay UK");
    const overview = within(screen.getByRole("region", { name: "Sales channels" }));
    expect(overview.queryByText("Shared stock")).toBeNull();
    expect(overview.getByRole("checkbox", { name: "eBay UK for all sizes" })).toBeChecked();
    expect(overview.getByLabelText("Amazon UK stock for FILTER-A")).toBeVisible();
    const ebay = screen.getByLabelText("eBay UK stock for FILTER-A");
    const amazon = screen.getByLabelText("Amazon UK stock for FILTER-A");
    expect(amazon).toHaveValue(7);
    expect(ebay).toHaveValue(7);
    expect(ebay).toHaveAttribute("max", "7");
    change("eBay UK stock for FILTER-A", "9");
    expect(ebay).toHaveValue(7);
    change("eBay UK stock for FILTER-A", "2");
    expect(amazon).toHaveValue(7);
    expect(ebay).toHaveValue(2);
    change("Amazon UK stock for FILTER-A", "0");
    expect(screen.getByText("Cap 0")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Use all available stock for eBay UK · FILTER-A" }));
    expect(ebay).toHaveValue(7);
    expect((await save()).preparation_changes).toEqual([expect.objectContaining({
        item_id: "first", amazon_allocated: 0, ebay_allocated: null,
    })]);
});

it("saves parcel details and marketplace stock on a single product without creating a size", async () => {
    await open(false, false, {
        variant_mode: "legacy", item_id: "first", variants: [], stock_quantity: 22,
        channel_items: [{ ...item, stock_limits: { amazon: null, ebay: null } }],
    });
    showOffers();
    const tracking = screen.getByRole("checkbox", { name: "Track Stock" });
    expect(tracking).not.toBeChecked();
    expect(screen.getByLabelText("Amazon UK stock for FILTER-A")).toBeDisabled();
    fireEvent.click(tracking);
    expect(screen.getByLabelText("Amazon UK stock for FILTER-A")).toHaveValue(22);
    change("Physical stock for FILTER-A", "8");
    expect(screen.getByLabelText("Amazon UK stock for FILTER-A")).toHaveValue(8);
    change("Amazon UK stock for FILTER-A", "2");
    const shipping = within(screen.getByRole("group", { name: "Shipping for FILTER-A" }));
    fireEvent.change(shipping.getByLabelText("Weight (kg)"), { target: { value: "1.25" } });
    fireEvent.click(shipping.getByLabelText("Own parcel for FILTER-A"));
    const saved = await save();
    expect(saved).toMatchObject({ item_id: "first", track_stock: true, variants: [], shipping_weight_kg: 1.25, ships_separately: true });
    expect(Number(saved.stock_quantity)).toBe(8);
    expect(saved.preparation_changes).toEqual([{ item_id: "first", amazon_allocated: 2 }]);
});

it("restores an explicit All and an explicit pause from a private product draft", () => {
    const { edits } = unpackDraft({ token: "draft", inventory_version: 1,
        fields: { preparation_changes: [{ item_id: "first", amazon_allocated: null, ebay_allocated: 0 }] } });
    expect(edits.first).toEqual({ amazon_allocated: "all", ebay_allocated: "0" });
});

it("shows the smaller available count without losing a saved limit", async () => {
    await open(true, false, { channel_items: [{ ...item, stock_limits: { amazon: 10, ebay: null } }] });
    expect(screen.getByLabelText("Amazon UK stock for FILTER-A")).toHaveValue(7);
    showOffers();
    expect(screen.getByText("Cap 10")).toBeVisible();
    expect(screen.getByLabelText("Amazon UK stock for FILTER-A")).toBeValid();
    expect(preparationChanges([{ ...item, stock_limits: { amazon: 10 } }], {})).toEqual([]);
});

it("copies current specifications into an eBay draft while saving independent edits and an inherited website price", async () => {
    await open(false, false, {
        price: "£720.00", variant_mode: "legacy", item_id: "first", variants: [], specifications: { Manufacturer: "Fläkt Woods", MPN: "ABC" },
        channel_items: [{ ...item, drafts: [], preparation: {}, website_price_pence: 72000 }],
    });
    toggle("FILTER-A", "eBay UK");
    const price = screen.getByLabelText("eBay UK price in pounds for FILTER-A");
    expect(price).toHaveValue("720.00");
    change("Website price in pounds for FILTER-A", "725");
    expect(price).toHaveValue("725.00");
    change("eBay UK price in pounds for FILTER-A", "800.50");
    change("Website price in pounds for FILTER-A", "730");
    expect(price).toHaveValue("800.50");
    fireEvent.click(screen.getByRole("button", { name: "Use website price for eBay UK · FILTER-A" }));
    expect(price).toHaveValue("730.00");
    fireEvent.click(screen.getByText(/^Marketplace details/, { selector: "summary" }));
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
    fireEvent.click(await screen.findByRole("button", { name: /eBay UK category Household Fans/ }, { timeout: 5000 }));
    change("Search eBay UK categories", "fan");
    fireEvent.click(screen.getByRole("button", { name: /Industrial Fans/ }));
    expect(screen.getByRole("button", { name: /eBay UK category Industrial Fans/ })).toBeVisible();
    expect(screen.getByRole("button", { name: "Use 45678 from specifications" })).toBeVisible();
    const saved = await save();
    expect(saved.price).toBe("£730.00");
    expect(saved.variants).toEqual([]);
    expect(saved.specifications).toEqual({ Manufacturer: "Revised manufacturer", MPN: "ABC", "eBay UK category ID": "45678" });
    expect(saved.channel_changes).toEqual([{ item_id: "first", channel: "ebay-uk", selected: true, price_override_pence: null }]);
    expect(saved.preparation_changes).toEqual([{ item_id: "first", brand: "Fan brand",
        manufacturer: "Revised manufacturer", mpn: "ABC", ebay_category: "12345" }]);
});

it("keeps an override on its own size and follows the one-unit website price on the other", async () => {
    await open(true, false, {
        channel_items: [
            { ...item, drafts: [{ channel: "ebay-uk", price_override_pence: 12500 }] },
            { ...product.channel_items[1], drafts: [{ channel: "ebay-uk", price_override_pence: null }] },
        ],
        quantity_price_tiers: [{ min_quantity: 1, max_quantity: 2, price: 110 }],
    });
    expect(screen.getByLabelText("eBay UK price in pounds for FILTER-A")).toHaveValue("125.00");
    change("Product or size", "second");
    expect(screen.getByLabelText("eBay UK price in pounds for FILTER-B")).toHaveValue("110.00");
    change("eBay UK price in pounds for FILTER-B", "119.95");
    change("Product or size", "first");
    expect(screen.getByLabelText("eBay UK price in pounds for FILTER-A")).toHaveValue("125.00");
    change("Product or size", "second");
    expect(screen.getByLabelText("eBay UK price in pounds for FILTER-B")).toHaveValue("119.95");
    const body = await save();
    expect(body.channel_changes).toEqual([{ item_id: "second", channel: "ebay-uk", selected: true, price_override_pence: 11995 }]);
    expect(body).not.toHaveProperty("preparation_changes");
});

it("changes optional labels with Google, eBay and Amazon listing requirements", async () => {
    await open(true, false, { channel_items: [{ ...item, drafts: [], matches: {}, preparation: {} }] });
    toggle("FILTER-A", "Google Shopping");
    expect(screen.getByLabelText("Manufacturer (optional)")).toBeEnabled();
    expect(screen.getByLabelText("Brand")).toBeEnabled();
    toggle("FILTER-A", "eBay UK");
    expect(screen.getByLabelText("Manufacturer")).toBeEnabled();
    change("eBay UK listing decision", "new");
    change("GTIN exemption reference (optional with a GTIN)", "Confirmed by supplier");
    expect(screen.getByLabelText("Manufacturer part number (MPN)")).toBeEnabled();
    change("GTIN (barcode number) (optional)", "036000291452");
    expect(screen.getByLabelText("Manufacturer part number (MPN) (optional)")).toBeEnabled();
    toggle("FILTER-A", "Amazon UK");
    change("Amazon UK listing decision", "new");
    expect(screen.getByLabelText("GTIN (barcode number)")).toBeEnabled();
    expect(screen.getByLabelText("GTIN exemption reference (optional)")).toBeEnabled();
});

it("plans the selected size without reducing website stock, and saves only product edits and the explicit link", async () => {
    await open();
    fireEvent.click(screen.getByText(/Readiness · Last saved/));
    expect(screen.getByText("Check the category.")).toBeVisible();
    expect(screen.getByLabelText("Physical stock for FILTER-A")).toHaveValue(10);
    change("Amazon UK stock for FILTER-A", "9");
    expect(screen.getByText(/Short by 2 units/)).toBeVisible();
    change("Amazon UK stock for FILTER-A", "4");
    expect(screen.queryByText("Stock details")).toBeNull();
    expect(screen.getByLabelText("Physical stock for FILTER-A")).toHaveValue(10);
    fireEvent.click(screen.getByText(/^Marketplace details/, { selector: "summary" }));
    expect(screen.getByText("Suggested · A1")).toBeVisible();
    expect(screen.getByText("Prepare a new listing")).toBeDisabled();
    expect(screen.getByText(/GTIN conflict A2/)).toBeDisabled();
    expect(screen.getByText(/SKU matches but the GTIN differs/)).toBeVisible();
    change("Amazon UK listing decision", "link:A1");
    expect(screen.getByText("Link on save · A1")).toBeVisible();
    change("Product or size", "second");
    expect(screen.queryByLabelText("Amazon UK stock for FILTER-B")).toBeNull();
    expect(screen.queryByLabelText("Amazon UK stock for FILTER-A")).toBeNull();
    change("Brand (optional)", "Test");
    change("Product or size", "first");
    expect(screen.getByLabelText("Amazon UK stock for FILTER-A")).toHaveValue("4");
    const body = await save();
    expect(body.inventory_version).toBe(6);
    expect(body).not.toHaveProperty("channel_items");
    expect(body.preparation_changes).toEqual([
        { item_id: "first", amazon_allocated: 4, amazon_match: "link", amazon_listing_id: "A1" },
        { item_id: "second", brand: "Test" },
    ]);
});

it("allows explicit unlinking after draft removal without adding Google stock controls", async () => {
    await open(true, true);
    toggle("FILTER-A", "Amazon UK");
    toggle("FILTER-A", "Google Shopping");
    expect(screen.getByLabelText("Physical stock for FILTER-A")).toHaveValue(10);
    expect(screen.queryByLabelText(/Google Shopping (price|stock)/)).toBeNull();
    fireEvent.click(screen.getByText(/^Marketplace details/, { selector: "summary" }));
    expect(screen.getByText(/This link stays on file/)).toBeVisible();
    change("Amazon UK listing decision", "unreviewed");
    expect(screen.getByText(/Saving removes the local link/)).toBeVisible();
    expect((await save()).preparation_changes).toEqual([{
        item_id: "first", amazon_allocated: 0, amazon_match: "unreviewed", amazon_listing_id: null,
    }]);
});

it("keeps marketplace prices and stock editable without offering or adding cost estimates", async () => {
    await open(true, false, { specifications: {
        "Packaging (£)": "2", "Shipping cost (£)": "5", "Amazon UK fee (%)": "12.5", "eBay fee (%)": "10",
    } });
    toggle("FILTER-A", "eBay UK");
    expect(screen.queryByText(/estimated profit/i)).toBeNull();
    expect(screen.queryAllByLabelText(/Unit cost|Packaging|Shipping cost|UK fee/i)).toHaveLength(0);
    expect(screen.getByLabelText("eBay UK price in pounds for FILTER-A")).toBeEnabled();
    change("Amazon UK price in pounds for FILTER-A", "75");
    change("Amazon UK stock for FILTER-A", "3");
    const body = await save();
    expect(body.channel_changes).toContainEqual({ item_id: "first", channel: "amazon-uk", selected: true, price_override_pence: 7500 });
    expect(body.preparation_changes).toEqual([{ item_id: "first", amazon_allocated: 3 }]);
});

it("releases the allocation when removing a marketplace draft", async () => {
    await open();
    toggle("FILTER-A", "Amazon UK");
    expect(screen.getByText(/release previously allocated/)).toBeVisible();
    const body = await save();
    expect(body.channel_changes).toEqual([{ item_id: "first", channel: "amazon-uk", selected: false }]);
    expect(body.preparation_changes).toEqual([{ item_id: "first", amazon_allocated: 0 }]);
});

it("prevents allocating to untracked and externally managed drafts", async () => {
    await open(false);
    toggle("FILTER-A", "eBay UK");
    expect(screen.getByLabelText("eBay UK stock for FILTER-A")).toBeDisabled();
    change("Amazon UK listing decision", "external");
    expect(screen.queryByLabelText("Amazon UK stock for FILTER-A")).toBeNull();
    expect(screen.queryByLabelText("Amazon UK price in pounds for FILTER-A")).toBeNull();
    expect(screen.getByText("Seller portal")).toBeVisible();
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

it("applies a percentage to each selected size's current website price without compounding or touching eBay", async () => {
    const shared = { ...item, stock_limits: { amazon: null, ebay: null } };
    const other = { ...shared, item_id: "second", sku: "FILTER-B", drafts: [], preparation: {} };
    await open(true, false, { channel_items: [other, shared] });
    const amazonA = "Amazon UK price in pounds for FILTER-A";
    const amazonB = "Amazon UK price in pounds for FILTER-B";
    const ebayB = "eBay UK price in pounds for FILTER-B";
    toggle("FILTER-B", "eBay UK");
    change(ebayB, "119.90");
    change("eBay UK stock for FILTER-B", "4");
    fireEvent.click(screen.getByText("Bulk edits by marketplace"));
    fireEvent.click(screen.getByLabelText("Amazon UK for all sizes"));
    change("Website price in pounds for FILTER-B", "111.11");
    expect(screen.getByLabelText(amazonB)).toHaveValue("111.11");
    pick("FILTER-A");
    expect(screen.getByLabelText(amazonA)).toHaveValue("120.00");
    pick("FILTER-B");
    change("Increase on website price (%)", "10");
    const bulk = within(screen.getByText("Bulk edits by marketplace").closest("details")!);
    const apply = bulk.getByRole("button", { name: "Apply increase" });
    fireEvent.click(apply);
    fireEvent.click(apply);
    expect(screen.getByLabelText(amazonB)).toHaveValue("122.22");
    pick("FILTER-A");
    expect(screen.getByLabelText(amazonA)).toHaveValue("132.00");
    pick("FILTER-B");
    expect(screen.getByLabelText(ebayB)).toHaveValue("119.90");
    pick("FILTER-A");
    change("Amazon UK stock for FILTER-A", "2");
    fireEvent.click(bulk.getByRole("button", { name: "Use all available stock" }));
    expect(screen.getByLabelText("Amazon UK stock for FILTER-A")).toHaveValue(7);
    pick("FILTER-B");
    expect(screen.getByLabelText("eBay UK stock for FILTER-B")).toHaveValue(4);
    fireEvent.click(bulk.getByRole("button", { name: "Use website prices" }));
    expect(screen.getByLabelText(amazonB)).toHaveValue("111.11");
    pick("FILTER-A");
    expect(screen.getByLabelText(amazonA)).toHaveValue("120.00");
    const body = await save();
    expect(body.channel_changes).toEqual(expect.arrayContaining([
        { item_id: "first", channel: "amazon-uk", selected: true, price_override_pence: null },
        { item_id: "second", channel: "amazon-uk", selected: true, price_override_pence: null },
        { item_id: "second", channel: "ebay-uk", selected: true, price_override_pence: 11990 },
    ]));
    expect(body.preparation_changes).toEqual(expect.arrayContaining([
        { item_id: "first", amazon_allocated: null },
        { item_id: "second", amazon_allocated: null, ebay_allocated: 4 },
    ]));
});

it("keeps approved selections and excludes externally managed sizes from bulk edits", async () => {
    const shared = { ...item, stock_limits: { amazon: null, ebay: null }, approved: ["amazon"] };
    const other = { ...shared, item_id: "second", sku: "FILTER-B", approved: [], preparation: { amazon_match: "external" } };
    await open(true, false, { channel_items: [shared, other] });
    showOffers();
    expect(screen.getByLabelText("Offer FILTER-A on Amazon UK")).toBeDisabled();
    expect(screen.getByLabelText("Amazon UK for all sizes")).toBeDisabled();
    pick("FILTER-B");
    expect(screen.queryByLabelText("Amazon UK price in pounds for FILTER-B")).toBeNull();
    fireEvent.click(screen.getByText("Bulk edits by marketplace"));
    change("Increase on website price (%)", "5.5");
    fireEvent.click(screen.getByRole("button", { name: "Apply increase" }));
    const body = await save();
    expect(body.channel_changes).toEqual([
        { item_id: "first", channel: "amazon-uk", selected: true, price_override_pence: 12660 },
    ]);
});

it("toggles editable sizes from the top while keeping approved listings and other channels", async () => {
    const approved = { ...item, approved: ["amazon"] };
    await open(true, false, { channel_items: [approved, product.channel_items[1]] });
    const all = screen.getByLabelText("Amazon UK for all sizes");
    expect(all).toBePartiallyChecked();
    fireEvent.click(all);
    expect(all).toBeChecked();
    pick("FILTER-B");
    expect(screen.getByLabelText("Offer FILTER-B on Amazon UK")).toHaveAttribute("aria-pressed", "true");
    fireEvent.click(screen.getByLabelText("Google Ads for all sizes"));
    fireEvent.click(all);
    expect(all).toBePartiallyChecked();
    pick("FILTER-A");
    expect(screen.getByLabelText("Offer FILTER-A on Amazon UK")).toHaveAttribute("aria-pressed", "true");
    expect(screen.getByLabelText("Offer FILTER-A on Google Ads")).toHaveAttribute("aria-pressed", "true");
    pick("FILTER-B");
    expect(screen.getByLabelText("Offer FILTER-B on Amazon UK")).toHaveAttribute("aria-pressed", "false");
    expect(screen.getByLabelText("Offer FILTER-B on Google Ads")).toHaveAttribute("aria-pressed", "true");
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
    pick("FILTER-B");
    expect(screen.getByLabelText("Offer FILTER-B on Amazon UK")).toHaveAttribute("aria-pressed", "false");
    pick("FILTER-A");
    expect(screen.getByLabelText("Offer FILTER-A on Amazon UK")).toHaveAttribute("aria-pressed", "false");
    const body = await save();
    expect(body.preparation_changes).toEqual([
        { item_id: "first", amazon_allocated: 0 },
        { item_id: "second", amazon_allocated: null },
    ]);
});

it("clones current prices and channel settings without copying stock, approvals or reservations", async () => {
    const source = {
        ...item, approved: ["amazon"], stock_limits: { amazon: null, ebay: 1 },
        drafts: [...item.drafts, { channel: "ebay-uk", price_override_pence: null }],
    };
    await open(true, false, { channel_items: [source, product.channel_items[1]] });
    change("Physical stock for FILTER-A", "11");
    change("Amazon UK price in pounds for FILTER-A", "131.25");
    change("Amazon UK stock for FILTER-A", "0");
    toggle("FILTER-A", "Google Ads");
    fireEvent.click(screen.getAllByRole("button", { name: "Clone" })[0]);

    pick("Row 2");
    expect(screen.getByLabelText("Offer Row 2 on Amazon UK")).toHaveAttribute("aria-pressed", "true");
    expect(screen.getByLabelText("Offer Row 2 on Amazon UK")).toBeEnabled();
    expect(screen.getByLabelText("Offer Row 2 on Google Ads")).toHaveAttribute("aria-pressed", "true");
    expect(screen.getByLabelText("Physical stock for Row 2")).toHaveValue(0);
    expect(screen.getByLabelText("Amazon UK stock for Row 2")).toHaveValue(0);
    expect(screen.getByLabelText("eBay UK stock for Row 2")).toHaveValue(0);
    expect(screen.getByLabelText("Amazon UK price in pounds for Row 2")).toHaveValue("131.25");
    change("Website price in pounds for Row 2", "99");
    expect(screen.getByLabelText("eBay UK price in pounds for Row 2")).toHaveValue("99.00");
    change("Amazon UK price in pounds for Row 2", "111.25");
    pick("FILTER-A");
    expect(screen.getByLabelText("Amazon UK price in pounds for FILTER-A")).toHaveValue("131.25");
    changeDimensions("Row 2");
    const body = await save();
    expect(body.variants[1]).toMatchObject({ attributes: { Finish: "A" }, shipping_length_cm: 15, stock: 0, safety_stock: 0 });
    expect(body.variants[1]).not.toHaveProperty("item_id");
    expect(body.variants[1]).not.toHaveProperty("client_key");
    expect(body.channel_changes).toEqual(expect.arrayContaining([
        { variant_index: 1, channel: "amazon-uk", selected: true, price_override_pence: 11125 },
        { variant_index: 1, channel: "ebay-uk", selected: true, price_override_pence: null },
        { variant_index: 1, channel: "google-ads", selected: true },
    ]));
    expect(body.preparation_changes).toContainEqual(expect.objectContaining({ variant_index: 1, amazon_allocated: 0, ebay_allocated: 0 }));
});

it("discards the choices for a removed saved size and a removed clone", async () => {
    await open(true, false, {
        channel_items: product.channel_items.map(row => ({ ...row, stock_limits: { amazon: null, ebay: null } })),
    });
    toggle("FILTER-B", "eBay UK");
    change("eBay UK stock for FILTER-B", "2");
    change("eBay UK price in pounds for FILTER-B", "100");
    change("Physical stock for FILTER-B", "0");
    remove("FILTER-B");
    expect(screen.queryByLabelText("Offer FILTER-B on eBay UK")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Clone" }));
    toggle("Row 2", "eBay UK");
    change("eBay UK stock for Row 2", "3");
    remove("Row 2");
    expect(screen.getByRole("combobox", { name: "Product or size" })).toHaveValue("first");
    const body = await save();
    expect(body).not.toHaveProperty("channel_changes");
    expect(body).not.toHaveProperty("preparation_changes");
    expect(body.variants).toHaveLength(1);
});

it("keeps the right offers when cloning a clone and removing the earlier copy", async () => {
    await open(true, false, {
        channel_items: product.channel_items.map(row => ({ ...row, stock_limits: { amazon: null, ebay: null } })),
    });
    fireEvent.click(screen.getAllByRole("button", { name: "Clone" })[0]);
    pick("Row 2");
    change("Amazon UK price in pounds for Row 2", "145.50");
    fireEvent.click(screen.getAllByRole("button", { name: "Clone" })[1]);
    pick("Row 3");
    expect(screen.getByLabelText("Amazon UK price in pounds for Row 3")).toHaveValue("145.50");
    pick("Row 2");
    change("Amazon UK price in pounds for Row 2", "99");
    remove("Row 2");
    pick("Row 2");
    expect(screen.getByLabelText("Amazon UK price in pounds for Row 2")).toHaveValue("145.50");
    changeDimensions("Row 2");
    const body = await save();
    expect(body.channel_changes).toEqual([
        { variant_index: 1, channel: "amazon-uk", selected: true, price_override_pence: 14550 },
    ]);
    expect(body.preparation_changes).toEqual([expect.objectContaining({ variant_index: 1, amazon_allocated: null })]);
});
