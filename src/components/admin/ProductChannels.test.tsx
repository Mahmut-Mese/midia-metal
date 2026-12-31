import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import ProductChannels, { channelChanges, createdDraftSummary, initialChannels, ProductDraftSummary, type Changes } from "./ProductChannels";
import { InitialOffers } from "./VariantChannels";

afterEach(cleanup);

const item = {
    item_id: "first", sku: "BF-495X495X47", size: "495 × 495 × 47 mm", website_price_pence: 1700, issues: [],
    drafts: [{ channel: "google-shopping" as const, price_override_pence: null }],
};
const product = {
    id: 10, active: true, channel_items: [item, { ...item, item_id: "second", sku: "BF-445X445X47", size: "445 × 445 × 47 mm", website_price_pence: 1600, drafts: [] }],
};

it("summarises selection by size and provides a single jump to edit offers", () => {
    const onEditSizes = vi.fn();
    const { rerender } = render(<ProductChannels product={product} changes={{}} onEditSizes={onEditSizes} />);
    const panel = within(screen.getByRole("region", { name: "Sales channels" }));
    const row = (name: string) => within(panel.getByRole("list", { name: "Channel selection by size" })).getByText(name).closest("li");
    expect(panel.getByText("Website · Active")).toBeVisible();
    expect(row("Google Shopping")).toHaveTextContent("1/2");
    expect(row("Google Ads")).toHaveTextContent("0/2");
    expect(panel.getAllByRole("checkbox")).toHaveLength(4);
    expect(panel.getByRole("checkbox", { name: "Google Shopping for all sizes" })).toBePartiallyChecked();
    expect(panel.getByRole("checkbox", { name: "Google Ads for all sizes" })).not.toBeChecked();
    expect(panel.queryByRole("spinbutton")).toBeNull();
    expect(panel.queryByRole("textbox")).toBeNull();
    fireEvent.click(panel.getByRole("button", { name: "Edit prices, stock and shipping" }));
    expect(onEditSizes).toHaveBeenCalledOnce();
    const changes: Changes = {
        "firstgoogle-ads": { item_id: "first", channel: "google-ads", selected: true, price: "" },
        "secondamazon-uk": { item_id: "second", channel: "amazon-uk", selected: true, price: "" },
    };
    rerender(<ProductChannels product={product} changes={changes} onEditSizes={onEditSizes} />);
    fireEvent.change(panel.getByLabelText("Product or size"), { target: { value: "second" } });
    expect(row("Google Shopping")).toHaveTextContent("1/2");
    expect(row("Google Ads")).toHaveTextContent("1/2");
    expect(row("Amazon UK")).toHaveTextContent("1/2");
    expect(channelChanges(changes)).toEqual([
        { item_id: "first", channel: "google-ads", selected: true },
        { item_id: "second", channel: "amazon-uk", selected: true, price_override_pence: null },
    ]);
});

it("selects only the rows with offer controls, including a pending copy", () => {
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

it("keeps both sets of initial choices in sync without assuming a single size price", () => {
    const onChange = vi.fn();
    const product = { price: "£20.00", variants: [{ price: "£25.00" }, { price: "£28.00" }] };
    const form = (changes: Changes) => <>
        <ProductChannels product={product} changes={changes} onChange={onChange} />
        <InitialOffers product={product} state={{ changes, onChange, edits: {}, onPrepare: vi.fn() }} />
    </>;
    const { rerender } = render(form({}));
    expect(screen.getByText("Website · Unsaved")).toBeVisible();
    expect(screen.queryByRole("combobox")).toBeNull();
    const choices = within(screen.getByRole("group", { name: "Channels for all new sizes" })).getAllByRole("checkbox");
    const top = within(screen.getByRole("region", { name: "Sales channels" })).getAllByRole("checkbox");
    expect(choices).toHaveLength(4);
    expect(top).toHaveLength(4);
    for (const [index, choice] of choices.entries()) {
        fireEvent.click(index % 2 ? choice : top[index]);
        rerender(form(onChange.mock.lastCall![0]));
        expect(top[index]).toBeChecked();
        expect(choice).toBeChecked();
    }
    expect(screen.getAllByText("2/2")).toHaveLength(4);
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
    expect(screen.getByText(status)).toBeVisible();
    expect(screen.getByText(reason)).toBeVisible();
    expect(screen.getAllByText("Unavailable")).toHaveLength(4);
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
    expect(notice).toHaveTextContent("Save a draft and reopen it");
    rerender(<ProductChannels publication product={{ active: false }} changes={changes} />);
    expect(notice).toHaveTextContent("Turn on Active");
    expect(notice).not.toHaveTextContent("Publish shows");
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
