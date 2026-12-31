import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import ProductChannels, { channelChanges, createdDraftSummary, initialChannels, ProductDraftSummary } from "./ProductChannels";

afterEach(cleanup);

const item = {
    item_id: "first", sku: "BF-495X495X47", size: "495 × 495 × 47 mm", website_price_pence: 1700, issues: [],
    drafts: [{ channel: "google-shopping" as const, price_override_pence: null }],
};
const product = {
    id: 10, active: true, channel_items: [item, { ...item, item_id: "second", sku: "BF-445X445X47", size: "445 × 445 × 47 mm", website_price_pence: 1600, drafts: [] }],
};

it("shows the website and each channel immediately, keeping free and paid Shopping separate by size", () => {
    const onChange = vi.fn();
    const { rerender } = render(<ProductChannels product={product} changes={{}} onChange={onChange} />);
    const panel = within(screen.getByRole("region", { name: "Sales channels" }));
    expect(panel.getByText("Website · Active")).toBeVisible();
    const free = panel.getByRole("checkbox", { name: "Google Shopping – Free listings" });
    const paid = panel.getByRole("checkbox", { name: "Google Ads – Paid Shopping" });
    expect(free).toBeChecked();
    expect(paid).not.toBeChecked();
    fireEvent.click(paid);
    const changes = onChange.mock.calls[0][0];
    expect(channelChanges(changes)).toEqual([{ item_id: "first", channel: "google-ads", selected: true }]);
    rerender(<ProductChannels product={product} changes={changes} onChange={onChange} />);
    expect(free).toBeChecked();
    expect(paid).toBeChecked();
    expect(panel.getByText("Free listings · £17.00")).toBeVisible();
    expect(panel.getByText("Paid Shopping · £17.00")).toBeVisible();
    expect(panel.queryByRole("textbox")).not.toBeInTheDocument();
    fireEvent.change(panel.getByLabelText("Product or size"), { target: { value: "second" } });
    expect(free).not.toBeChecked();
    expect(paid).not.toBeChecked();
    expect(panel.getByText("Paid Shopping · £16.00")).toBeVisible();
    fireEvent.click(panel.getByRole("checkbox", { name: "Amazon UK" }));
    expect(channelChanges(onChange.mock.calls[1][0])).toEqual([
        { item_id: "first", channel: "google-ads", selected: true },
        { item_id: "second", channel: "amazon-uk", selected: true, price_override_pence: null },
    ]);
});

it("allows all destinations before the first save without assuming a single size price", () => {
    const onChange = vi.fn();
    const newProduct = { price: "£20.00", variants: [{ price: "£25.00" }, { price: "£28.00" }] };
    const { rerender } = render(<ProductChannels product={newProduct} changes={{}} onChange={onChange} />);
    expect(screen.getByText("Website · Unsaved")).toBeVisible();
    expect(screen.queryByRole("combobox")).toBeNull();
    expect(screen.getByText(/for every size/)).toBeVisible();
    for (const choice of screen.getAllByRole("checkbox")) {
        expect(choice).toBeEnabled();
        fireEvent.click(choice);
        rerender(<ProductChannels product={newProduct} changes={onChange.mock.lastCall![0]} onChange={onChange} />);
    }
    expect(screen.getByText("4 selected")).toBeVisible();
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
    render(<ProductChannels product={row} changes={{}} onChange={vi.fn()} />);
    expect(screen.getByText(status)).toBeVisible();
    expect(screen.getByText(reason)).toBeVisible();
    const choices = screen.getAllByRole("checkbox");
    expect(choices).toHaveLength(4);
    for (const choice of choices) {
        expect(choice).toBeVisible();
        expect(choice).toBeDisabled();
    }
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
        preparationEdits={{ first: edit }} onChange={vi.fn()} />;
    const { rerender } = render(panel());
    const notice = screen.getByRole("status");
    expect(notice).toHaveTextContent("Publish shows this product on the QA website.");
    expect(notice).toHaveTextContent("Amazon UK · Sandbox only This product won’t be submitted. Category missing.");
    expect(notice).toBeVisible();
    rerender(panel({ amazon_category: "Filters" }));
    expect(notice).not.toHaveTextContent("Category missing");
    expect(notice).toHaveTextContent("Assign units");
    rerender(panel({ amazon_category: "Filters", amazon_allocated: "1" }));
    expect(notice).toHaveTextContent("No public listing is created");
    expect(notice).not.toHaveTextContent("won’t be submitted");
    rerender(panel({ amazon_category: " ", amazon_allocated: "1" }));
    expect(notice).toHaveTextContent("Category missing");
});

it("warns about another selected size and removes the warning when unchecked", () => {
    const row = { ...product, channel_items: [item, { ...amazon, item_id: "second", sku: "FILTER-2" }] };
    const { rerender } = render(<ProductChannels publication product={row} changes={{}} onChange={vi.fn()} />);
    const notice = screen.getByRole("status");
    expect(notice).toHaveTextContent("Google Shopping");
    expect(notice).toHaveTextContent("FILTER-2 won’t be submitted. Category missing.");
    rerender(<ProductChannels publication product={row} changes={{
        "secondamazon-uk": { item_id: "second", channel: "amazon-uk", selected: false, price: "" },
    }} onChange={vi.fn()} />);
    expect(notice).not.toHaveTextContent("Amazon UK");
    expect(notice).toHaveTextContent("Google Shopping");
});

it("explains how new and inactive products can be prepared for publication", () => {
    const changes = { "amazon-uk": { channel: "amazon-uk" as const, selected: true, price: "" } };
    const { rerender } = render(<ProductChannels publication product={{ active: true }} changes={changes} onChange={vi.fn()} />);
    const notice = screen.getByRole("status");
    expect(notice).toHaveTextContent("Save a draft and reopen it");
    rerender(<ProductChannels publication product={{ active: false }} changes={changes} onChange={vi.fn()} />);
    expect(notice).toHaveTextContent("Turn on Active");
    expect(notice).not.toHaveTextContent("Publish shows");
});

it("uses suggested categories until an admin explicitly clears them", () => {
    const row = { ...product, specifications: { "Amazon category": "Filters" }, channel_items: [amazon] };
    const { rerender } = render(<ProductChannels publication product={row} changes={{}} onChange={vi.fn()} />);
    const notice = screen.getByRole("status");
    expect(notice).toHaveTextContent("Enable Track Stock");
    rerender(<ProductChannels publication product={row} changes={{}} onChange={vi.fn()}
        preparationEdits={{ first: { amazon_category: "" } }} />);
    expect(notice).toHaveTextContent("Category missing");
});
