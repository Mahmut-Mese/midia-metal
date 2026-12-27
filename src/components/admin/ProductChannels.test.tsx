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
