import * as api from "@/lib/api";
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import ProductChannels, { channelChanges, createdDraftSummary, initialChannels, ProductDraftSummary, type Changes } from "./ProductChannels";
import { inheritOffers, offerChangesForSave, withPendingOffers } from "@/lib/variantOffers";

afterEach(() => { cleanup(); vi.restoreAllMocks(); });

const item = {
    item_id: "first", sku: "BF-495X495X47", size: "495 × 495 × 47 mm", website_price_pence: 1700, issues: [],
    drafts: [{ channel: "google-shopping" as const, price_override_pence: null }],
};
const product = {
    id: 10, active: true, channel_items: [item, { ...item, item_id: "second", sku: "BF-445X445X47", size: "445 × 445 × 47 mm", website_price_pence: 1600, drafts: [] }],
};

it("uses four top-level checkboxes without duplicate labels, counts or links", () => {
    const { rerender } = render(<ProductChannels product={product} changes={{}} onChange={vi.fn()} />);
    const panel = within(screen.getByRole("region", { name: "Sales channels" }));
    const labels = panel.getByRole("list", { name: "Channel selection by size" });
    expect(labels).toHaveTextContent(/^Amazon UKeBay UKGoogle ShoppingGoogle Ads$/);
    expect(panel.queryByText(/Website ·|All selected|Not selected|Available/)).toBeNull();
    expect(panel.getAllByRole("checkbox")).toHaveLength(4);
    expect(panel.getByRole("checkbox", { name: "Google Shopping for all sizes" })).toBePartiallyChecked();
    expect(panel.getByRole("checkbox", { name: "Google Ads for all sizes" })).not.toBeChecked();
    expect(panel.queryByRole("button", { name: /Edit prices|Edit sizes/ })).toBeNull();
    const changes: Changes = {
        "firstgoogle-ads": { item_id: "first", channel: "google-ads", selected: true, price: "" },
        "secondamazon-uk": { item_id: "second", channel: "amazon-uk", selected: true, price: "" },
    };
    rerender(<ProductChannels product={product} changes={changes} onChange={vi.fn()} onPrepare={vi.fn()} />);
    expect(panel.queryByLabelText("Product or size")).toBeNull();
    for (const name of ["Google Shopping", "Google Ads", "Amazon UK"])
        expect(panel.getByLabelText(name + " for all sizes")).toBePartiallyChecked();
    fireEvent.click(panel.getByText("Marketplace prices and stock"));
    expect(panel.getByLabelText("Amazon UK price in pounds for BF-445X445X47")).toHaveValue("16.00");
    expect(panel.queryByLabelText("Amazon UK price in pounds for BF-495X495X47")).toBeNull();
    expect(panel.queryByRole("button", { name: /^Offer / })).toBeNull();
    expect(panel.queryByText(/Include this size|Exclude this size/)).toBeNull();
    expect(panel.getAllByRole("checkbox")).toHaveLength(4);
    expect(channelChanges(changes)).toEqual([
        { item_id: "first", channel: "google-ads", selected: true },
        { item_id: "second", channel: "amazon-uk", selected: true, price_override_pence: null },
    ]);
});

it("keeps marketplace details attached to the matching SKU as dimensions and options change", async () => {
    const form = (finish: string) => <ProductChannels product={{ ...product,
        channel_items: product.channel_items.map(row => ({ ...row, preparation: {} })),
        variants: [{ item_id: "first" }, { item_id: "second", attributes: { Size: "30 × 20 × 10 cm", Finish: finish } }],
    }} changes={{}} preparationEdits={{ second: { brand: "Filter Co" } }} onPrepare={vi.fn()} />;
    const { rerender } = render(form("Gold"));
    fireEvent.click(screen.getByText("Marketplace details and listing matches"));
    const group = await screen.findByRole("group", { name: "Marketplace details for BF-445X445X47" });
    const summary = within(group).getByText(/Gold/);
    expect(group).toHaveTextContent("30 × 20 × 10 cm");
    fireEvent.click(summary);
    expect(await within(group).findByLabelText(/^Brand/)).toHaveValue("Filter Co");
    rerender(form("Brushed"));
    expect(group).toHaveTextContent("Brushed");
    expect(group).not.toHaveTextContent("Gold");
    expect(within(group).getByLabelText(/^Brand/)).toHaveValue("Filter Co");
});

it("clears eBay for all editable sizes while retaining approved listings", () => {
    const onChange = vi.fn();
    const drafts = [{ channel: "ebay-uk" as const, price_override_pence: null }];
    const items = [
        { ...item, drafts, approved: ["ebay" as const] },
        { ...product.channel_items[1], drafts },
        { ...item, item_id: "new:1", sku: "Row 3", drafts: [] },
    ];
    const form = (changes: Changes) => <ProductChannels product={{ ...product, channel_items: items }}
        changes={changes} onChange={onChange} onPrepare={vi.fn()} />;
    const { rerender } = render(form({}));
    const ebay = screen.getByLabelText("eBay UK for all sizes");
    expect(ebay).toBePartiallyChecked();
    fireEvent.click(ebay);
    rerender(form(onChange.mock.lastCall![0]));
    expect(ebay).toBeChecked();
    fireEvent.click(ebay);
    const changes = onChange.mock.lastCall![0];
    expect(channelChanges(changes)).toEqual(expect.arrayContaining([
        { item_id: "second", channel: "ebay-uk", selected: false },
        { item_id: "new:1", channel: "ebay-uk", selected: false },
    ]));
    expect(channelChanges(changes)).toHaveLength(2);
    rerender(form(changes));
    expect(ebay).toBePartiallyChecked();
});

it("inherits only product-wide choices on a new zero-stock combination and maps it to its final row", () => {
    const previous = withPendingOffers({ ...product, inventory_version: 3, track_stock: true,
        variants: [{ item_id: "first" }, { client_key: "new:1" }] });
    const edits = { first: { amazon_allocated: "20" } };
    const changes: Changes = {
        "firstamazon-uk": { item_id: "first", channel: "amazon-uk", selected: true, price: "18.00" },
        "new:1amazon-uk": { item_id: "new:1", channel: "amazon-uk", selected: true, price: "20.00" },
    };
    const next = inheritOffers(previous, "new:2", changes, edits);
    expect(next.edits).toBe(edits);
    expect(next.changes["new:2google-shopping"]).toBeUndefined();
    const rows = [{ client_key: "new:2", stock: 0 }, ...previous.variants];
    const current = withPendingOffers({ ...product, track_stock: true, variants: rows });
    const saved = offerChangesForSave(current, rows, next.changes, next.edits);
    expect(saved.channels).toContainEqual({ variant_index: 0, channel: "amazon-uk", selected: true, price_override_pence: null });
    expect(saved.preparation).toEqual([{ item_id: "first", amazon_allocated: 20 }]);
    expect(inheritOffers({ ...previous, inventory_version: 0 }, "new:2", changes, edits).changes).toBe(changes);
});

it("selects every eligible size, including a pending copy", () => {
    const onChange = vi.fn();
    const pending = { ...item, item_id: "new:1", sku: "Row 2", drafts: [] };
    const form = (changes: Changes) => <ProductChannels changes={changes} onChange={onChange}
        product={{ ...product, variants: [{ item_id: "first" }, { client_key: "new:1" }, { price: "22" }],
            channel_items: [...product.channel_items, pending] }} />;
    const { rerender } = render(form({}));
    const all = screen.getByLabelText("Google Shopping for all sizes");
    expect(all).toBePartiallyChecked();
    fireEvent.click(all);
    const changes = onChange.mock.lastCall![0];
    expect(channelChanges(changes)).toEqual([{ item_id: "new:1", channel: "google-shopping", selected: true }]);
    rerender(form(changes));
    expect(all).toBeChecked();
    fireEvent.click(all);
    expect(channelChanges(onChange.mock.lastCall![0])).toEqual([
        { item_id: "new:1", channel: "google-shopping", selected: false },
        { item_id: "first", channel: "google-shopping", selected: false },
    ]);
});

it("combines duplicate issues in one expandable list without hiding the affected channels", () => {
    const drafts = [...item.drafts, { channel: "google-ads" as const, price_override_pence: null }];
    render(<ProductChannels product={{ ...product, channel_items: [{ ...item, drafts }] }} changes={{}} publication />);
    const issues = screen.getByText("Issues to resolve (1)");
    const reason = screen.getByText(/Enable Track Stock/);
    expect(reason).not.toBeVisible();
    fireEvent.click(issues);
    expect(reason).toBeVisible();
    expect(reason).toHaveTextContent("Google Shopping and Google Ads");
    expect(screen.getByText(/Google publishing is off/)).toBeVisible();
});

it("sets initial choices at the top without assuming a single size price", () => {
    const onChange = vi.fn();
    const product = { price: "£20.00", variants: [{ price: "£25.00" }, { price: "£28.00" }] };
    const form = (changes: Changes) => <ProductChannels product={product} changes={changes} onChange={onChange} />;
    const { rerender } = render(form({}));
    expect(screen.queryByText("Website · Unsaved")).toBeNull();
    expect(screen.queryByRole("combobox")).toBeNull();
    const choices = screen.getAllByRole("checkbox");
    expect(choices).toHaveLength(4);
    for (const choice of choices) {
        fireEvent.click(choice);
        rerender(form(onChange.mock.lastCall![0]));
        expect(choice).toBeChecked();
    }
    expect(screen.queryByText("2/2")).toBeNull();
    expect(screen.queryByText(/£25.00/)).toBeNull();
    expect(screen.queryByText(/Local checks passed/)).toBeNull();
    expect(initialChannels(onChange.mock.lastCall![0])).toEqual([
        { channel: "amazon-uk", price_override_pence: null },
        { channel: "ebay-uk", price_override_pence: null },
        { channel: "google-shopping" }, { channel: "google-ads" },
    ]);
    fireEvent.change(screen.getByLabelText("eBay UK price in pounds"), { target: { value: "-1" } });
    expect(() => initialChannels(onChange.mock.lastCall![0])).toThrow(/positive marketplace price/);
});

it("reports only the saved destinations and their actual readiness checks", () => {
    expect(createdDraftSummary({ channel_items: [{ ...item, readiness: {
        "amazon-uk": ["Allocate stock."], "google-shopping": ["Add a photo."],
    } }] })).toBe("1 draft saved. 1 needs review. Add a photo.");
    expect(createdDraftSummary(product)).toBe("1 draft saved. Local checks passed.");
});

it.each([
    [{ price_on_request: true }, "Website · Unsaved", /Set a fixed price/],
    [{ id: 12, active: true, price_on_request: true }, "Website · Enquiry", /Set a fixed price/],
    [{ id: 13, active: true, inventory_review: "Check duplicate rows." }, "Website · Active", /Review the options/],
] as const)("explains why unavailable channels are disabled for %o", (row, status, reason) => {
    render(<ProductChannels product={row} changes={{}} />);
    expect(screen.queryByText(status)).toBeNull();
    expect(screen.getByText(reason)).toBeVisible();
    expect(screen.queryByText("Unavailable")).toBeNull();
    for (const checkbox of screen.getAllByRole("checkbox")) expect(checkbox).toBeDisabled();
});

it("shows each saved draft destination once across all sizes in the Products list", () => {
    render(<ProductDraftSummary product={{ channel_items: [item, { ...item, item_id: "second",
        drafts: [...item.drafts, { channel: "google-ads", price_override_pence: null }] }] }} />);
    expect(screen.getByText("Drafts · Google Shopping, Google Ads")).toBeVisible();
});

const amazon = {
    ...item, drafts: [{ channel: "amazon-uk" as const, price_override_pence: null }],
    preparation: { amazon_allocated: 0, amazon_match: "new" as const, gtin: "1234567890128", brand: "Midia", manufacturer: "Midia" },
    readiness: { "amazon-uk": ["Choose a marketplace category."] },
};

it("updates QA publication warnings from edits before saving, independently of last saved checks", () => {
    const row = { ...product, channel_items: [amazon], track_stock: true };
    const panel = (edit = {}) => <ProductChannels publication product={row} changes={{}}
        preparationEdits={{ first: edit }} />;
    const { rerender } = render(panel());
    const notice = screen.getByRole("status");
    expect(notice).toHaveTextContent("Publish shows this product on the QA website.");
    expect(notice).toHaveTextContent("Category missing.");
    expect(notice).toBeVisible();
    rerender(panel({ amazon_category: "Filters" }));
    expect(notice).not.toHaveTextContent("Category missing");
    expect(notice).toHaveTextContent("Assign stock to this size.");
    rerender(panel({ amazon_category: "Filters", amazon_allocated: "1" }));
    expect(notice).toHaveTextContent("Amazon UK uses the sandbox only.");
    expect(notice).not.toHaveTextContent("Issues to resolve");
    rerender(panel({ amazon_category: " ", amazon_allocated: "1" }));
    expect(notice).toHaveTextContent("Category missing");
});

it("keeps current draft checks but hides the published readiness report", () => {
    const row = { ...product, channel_items: [amazon], track_stock: true };
    render(<ProductChannels publication editingDraft product={row} changes={{}}
        preparationEdits={{ first: { amazon_category: "Filters" } }} />);
    expect(screen.queryByText("Readiness · Last saved")).toBeNull();
    expect(screen.queryByText("Choose a marketplace category.")).toBeNull();
    expect(screen.getByRole("status")).toHaveTextContent("Assign stock to this size.");
});

it("warns about another selected size and removes the warning when unchecked", () => {
    const row = { ...product, channel_items: [item, { ...amazon, item_id: "second", sku: "FILTER-2" }] };
    const { rerender } = render(<ProductChannels publication product={row} changes={{}} />);
    const notice = screen.getByRole("status");
    expect(notice).toHaveTextContent("Google Shopping");
    expect(notice).toHaveTextContent("FILTER-2 · Category missing.");
    rerender(<ProductChannels publication product={row} changes={{
        "secondamazon-uk": { item_id: "second", channel: "amazon-uk", selected: false, price: "" },
    }} />);
    expect(notice).not.toHaveTextContent("Category missing");
    expect(notice).toHaveTextContent("Google Shopping");
});

it("explains how new and inactive products can be prepared for publication", () => {
    const changes = { "amazon-uk": { channel: "amazon-uk" as const, selected: true, price: "" } };
    const { rerender } = render(<ProductChannels publication product={{ active: true }} changes={changes} />);
    const notice = screen.getByRole("status");
    expect(notice).toHaveTextContent("Add a size to configure its marketplace details");
    rerender(<ProductChannels publication product={{ active: false }} changes={changes} />);
    expect(notice).toHaveTextContent("Turn on Active");
    expect(notice).not.toHaveTextContent("Publish shows");
});

it("reviews local listing matches for a prospective SKU before saving or publishing", async () => {
    const read = vi.spyOn(api, "apiFetch").mockResolvedValue({
        matches: { "amazon-uk": [{ listing_id: "A123", sku: "BF-S", title: "Small filter" }] },
    });
    const row = { client_key: "new:1", attributes: { Size: "S" }, price: "8" };
    const product = withPendingOffers({
        id: 88, product_code: "BF", inventory_version: 0,
        variants: [row, { ...row, client_key: "new:2", attributes: { Size: "L" } }],
    }, true);
    const changes: Changes = {
        "new:1amazon-uk": { item_id: "new:1", channel: "amazon-uk", selected: true, price: "" },
    };
    const onPrepare = vi.fn();
    render(<ProductChannels publication product={product} changes={changes} onPrepare={onPrepare} />);
    expect(read).not.toHaveBeenCalled();
    fireEvent.click(screen.getByText("Marketplace details and listing matches"));
    expect(await screen.findByRole("option", { name: /Link A123/ })).toBeEnabled();
    expect(read.mock.calls[0][0]).toBe("/admin/product-listing-matches?code=BF&selection=%7B%22Size%22%3A%22S%22%7D&multiple=1");
    expect(screen.getByRole("option", { name: "Prepare a new listing" })).toBeDisabled();
    fireEvent.change(screen.getByLabelText("Amazon UK listing decision"), { target: { value: "link:A123" } });
    expect(onPrepare).toHaveBeenCalledWith({ "new:1": { amazon_match: "link", amazon_listing_id: "A123" } });
    expect(read).toHaveBeenCalledTimes(1);
});

it("uses suggested categories until an admin explicitly clears them", () => {
    const row = { ...product, specifications: { "Amazon category": "Filters" }, channel_items: [amazon] };
    const { rerender } = render(<ProductChannels publication product={row} changes={{}} />);
    const notice = screen.getByRole("status");
    expect(notice).toHaveTextContent("Enable Track Stock");
    rerender(<ProductChannels publication product={row} changes={{}}
        preparationEdits={{ first: { amazon_category: "" } }} />);
    expect(notice).toHaveTextContent("Category missing");
});
