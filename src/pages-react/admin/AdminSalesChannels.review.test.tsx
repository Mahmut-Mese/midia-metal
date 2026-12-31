import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { apiFetch } from "@/lib/api";
import AdminSalesChannels from "./AdminSalesChannels";

vi.mock("@/lib/api", () => ({ apiFetch: vi.fn() }));
const request = vi.mocked(apiFetch);
const result = {
    view: "website", as_of: "2026-12-26T12:00:00Z", connected: true,
    product_count: 30, item_count: 30, live_count: 30, total: 30, page: 2, last_page: 2,
    catalogue_counts: { review: 5, repeated: 3, conflicts: 2, options: 0, specifications: 1, enquiries: 4 },
    orders: { total: 0, sales_pence: 0, awaiting_dispatch: 0, recent: [], filters: {} },
    items: [] as unknown[],
};
const item = {
    product_id: 42, item_id: null, name: "Sink top", sku: "SINK", size: "", image: "", price_pence: null,
    status: "Review options", issues: ["Check the packed weight.", "Review specifications."],
};
const ebayDraft = (environment: string | null) => ({
    ...result, view: "ebay-uk", connection: { status: "verified", checked_at: result.as_of, environment },
    items: [{ ...item, item_id: "sku-id", status: "Draft", price_pence: 1299, stock_units: 2, planned: true,
        issues: [], decision: { action: "approve", review: "saved-version" } }],
});

afterEach(() => {
    cleanup();
    request.mockReset();
});

describe("Sales Channels catalogue review", () => {
    it("filters the whole catalogue, preserves search and opens the existing editor without inventing a size", async () => {
        request.mockResolvedValueOnce(result).mockResolvedValueOnce({ ...result, page: 1, last_page: 1, total: 1, items: [item] })
            .mockResolvedValueOnce({ ...result, catalogue_counts: null, view: "ebay-uk", page: 1, last_page: 1, total: 0 });
        render(<MemoryRouter initialEntries={["/admin/sales-channels?view=website&search=SINK&page=2"]}>
            <AdminSalesChannels />
        </MemoryRouter>);
        const filter = await screen.findByRole("combobox", { name: "Catalogue review" });
        expect(filter).toHaveDisplayValue("All products · 5 need review");
        expect(screen.getByRole("option", { name: "Conflicting options (2)" })).toBeInTheDocument();
        fireEvent.change(filter, { target: { value: "conflicts" } });
        expect(await screen.findByText("Check the packed weight.")).toBeVisible();
        expect(request).toHaveBeenLastCalledWith("/admin/sales-channels/website?search=SINK&catalogue=conflicts", expect.anything());
        fireEvent.click(screen.getByText("1 more check"));
        expect(screen.getByText("Review specifications.")).toBeVisible();
        expect(screen.getByRole("link", { name: "Edit SINK" })).toHaveAttribute("href", "/admin/products?edit=42");
        fireEvent.click(screen.getByRole("link", { name: "eBay UK" }));
        expect(await screen.findByText("No eBay UK drafts yet")).toBeVisible();
        expect(request).toHaveBeenLastCalledWith("/admin/sales-channels/ebay-uk?", expect.anything());
        expect(screen.queryByLabelText("Catalogue review")).toBeNull();
    });

    it.each(["Sandbox", "Production"])("requires confirmation of the exact eBay %s review before posting approval", async label => {
        const draft = ebayDraft(label.toLowerCase());
        request.mockResolvedValueOnce(draft).mockResolvedValueOnce({ recorded: true })
            .mockResolvedValueOnce({ ...draft, items: [{ ...item, status: "Approved" }] });
        render(<MemoryRouter initialEntries={["/admin/sales-channels?view=ebay-uk"]}>
            <AdminSalesChannels />
        </MemoryRouter>);
        expect(await screen.findByText("2 planned")).toBeVisible();
        expect(screen.getByText(`eBay UK (${label}) account access verified.`)).toBeVisible();
        fireEvent.click(screen.getByText("Approve sync"));
        expect(screen.getByText(`eBay UK (${label}) · SINK · £12.99 · 2 units`)).toBeVisible();
        expect(Boolean(screen.queryByText(/to the eBay Sandbox\./))).toBe(label === "Sandbox");
        fireEvent.click(screen.getByText("Cancel"));
        expect(request).toHaveBeenCalledTimes(1);
        fireEvent.click(screen.getByText("Approve sync"));
        fireEvent.click(screen.getByText("Confirm approve sync"));
        expect(await screen.findByText("Approved")).toBeVisible();
        expect(request.mock.calls[1][0]).toBe("/admin/sales-channels/ebay-uk/listing");
        expect(JSON.parse(request.mock.calls[1][1]?.body as string)).toEqual({
            action: "approve", sku: "SINK", confirmed: true, review: "saved-version",
        });
    });

    it("hides eBay approvals if the destination is unknown", async () => {
        request.mockResolvedValueOnce(ebayDraft(null));
        render(<MemoryRouter initialEntries={["/admin/sales-channels?view=ebay-uk"]}>
            <AdminSalesChannels />
        </MemoryRouter>);
        expect(await screen.findByText("2 planned")).toBeVisible();
        expect(screen.queryByText("Approve sync")).toBeNull();
    });

    it("reloads refreshed Sandbox offers and reports a failed refresh separately from seller access", async () => {
        const sandbox = ebayDraft("sandbox");
        request.mockResolvedValueOnce(sandbox)
            .mockResolvedValueOnce({ ...sandbox, offers_refreshed: false })
            .mockResolvedValueOnce({ ...sandbox, offers_refreshed: true })
            .mockResolvedValueOnce({ ...sandbox, offers_checked_at: result.as_of, items: [] });
        render(<MemoryRouter initialEntries={["/admin/sales-channels?view=ebay-uk"]}>
            <AdminSalesChannels />
        </MemoryRouter>);
        fireEvent.click(await screen.findByText("Recheck"));
        expect(await screen.findByText(/Couldn’t refresh offers/)).toBeVisible();
        expect(screen.getByText("eBay UK (Sandbox) account access verified.")).toBeVisible();
        expect(request).toHaveBeenCalledTimes(2);
        fireEvent.click(screen.getByText("Recheck"));
        expect(await screen.findByText(/Offers checked/)).toBeVisible();
        expect(screen.queryByText(/Couldn’t refresh offers/)).toBeNull();
        expect(request).toHaveBeenLastCalledWith("/admin/sales-channels/ebay-uk?", expect.anything());
    });

    it("reloads eBay listings instead of relabelling a pending confirmation when the environment changes", async () => {
        const sandbox = ebayDraft("sandbox");
        const production = ebayDraft("production");
        request.mockResolvedValueOnce(sandbox).mockResolvedValueOnce(production).mockResolvedValueOnce({ ...production, items: [] });
        render(<MemoryRouter initialEntries={["/admin/sales-channels?view=ebay-uk"]}>
            <AdminSalesChannels />
        </MemoryRouter>);
        fireEvent.click(await screen.findByText("Approve sync"));
        expect(screen.getByText("Confirm approve sync")).toBeVisible();
        fireEvent.click(screen.getByText("Recheck"));
        expect(await screen.findByText("eBay UK (Production) account access verified.")).toBeVisible();
        expect(screen.queryByText("Confirm approve sync")).toBeNull();
        expect(screen.queryByText("SINK")).toBeNull();
        expect(request).toHaveBeenLastCalledWith("/admin/sales-channels/ebay-uk?", expect.anything());
    });

    it.each([["amazon-uk", "2 allocated"], ["google-ads", "2 shared with website"]])(
        "shows %s stock as a draft and keeps the normal size link", async (view, stock) => {
            request.mockResolvedValueOnce({ ...result, view, catalogue_counts: null, items: [
                { ...item, status: "Draft", item_id: "sku-id", stock_units: 2, issues: [] },
            ] });
            render(<MemoryRouter initialEntries={["/admin/sales-channels?view=" + view]}>
                <AdminSalesChannels />
            </MemoryRouter>);
            expect(await screen.findByText(stock)).toBeVisible();
            expect(screen.getByText("Draft")).toBeVisible();
            expect(screen.getByText("Local checks passed")).toBeVisible();
            expect(screen.getByRole("link", { name: "Sink top" })).toHaveAttribute("href", "/admin/products?edit=42&item=sku-id");
        },
    );
});
