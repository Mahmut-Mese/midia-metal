import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter, Outlet, Route, Routes } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { apiFetch } from "@/lib/api";
import AdminSalesChannels from "./AdminSalesChannels";

vi.mock("@/lib/api", () => ({ apiFetch: vi.fn() }));
const request = vi.mocked(apiFetch);
const empty = { configured: true, connection: null, checked_at: null, errors: [], listing: null, orders: [] };
const checked = {
    ...empty, connection: true, checked_at: "2026-12-29T13:20:00Z",
    listing: { title: "Test mug", sku: "MUG-1", asin: "B000123456", price_minor: 1299, currency: "USD", quantity: 0 },
    orders: [{ number: "TEST-1", status: "UNSHIPPED", placed_at: "2026-04-21T08:36:12Z", units: 1, total_minor: 1950, currency: "GBP" }],
};
const response = {
    view: "amazon-uk", connected: false, connection: { status: "disabled" }, as_of: checked.checked_at,
    product_count: 0, item_count: 0, live_count: 0, page: 1, last_page: 1, total: 0, items: [],
    orders: { total: 0, sales_pence: 0, awaiting_dispatch: 0, unreconciled: 0, recent: [], filters: {} },
};
function open(amazon_sandbox: unknown, role = "super_admin", view = "amazon-uk") {
    request.mockResolvedValueOnce({ ...response, view, amazon_sandbox });
    render(<MemoryRouter initialEntries={["/admin/sales-channels?view=" + view]}>
        <Routes><Route path="/admin" element={<Outlet context={role} />}>
            <Route path="sales-channels" element={<AdminSalesChannels />} />
        </Route></Routes>
    </MemoryRouter>);
}
afterEach(() => { cleanup(); request.mockReset(); });

describe("Amazon sandbox", () => {
    it("runs only on demand, blocks duplicate requests and keeps samples separate from the channel", async () => {
        open(empty);
        let finish!: (value: unknown) => void;
        request.mockReturnValueOnce(new Promise(resolve => { finish = resolve; }));
        const run = await screen.findByRole("button", { name: "Run sandbox test" });
        expect(request).toHaveBeenCalledTimes(1);
        expect(screen.queryByText(/access is disabled/)).toBeNull();
        fireEvent.click(run);
        expect(run).toBeDisabled();
        fireEvent.click(run);
        expect(request).toHaveBeenCalledTimes(2);
        expect(request).toHaveBeenLastCalledWith("/admin/sales-channels/amazon-uk/sandbox",
            expect.objectContaining({ method: "POST", body: "{}" }));
        await act(async () => { finish({ amazon_sandbox: checked }); });
        const panel = within(screen.getByRole("region", { name: "Amazon sandbox" }));
        expect(panel.getByText("Sandbox connected")).toBeVisible();
        expect(panel.getByText(/Last checked .* UK/)).toBeVisible();
        expect(panel.getByText("Test mug")).toBeVisible();
        expect(panel.getByText("USD 12.99")).toBeVisible();
        expect(panel.getByText("0")).toBeVisible();
        expect(panel.getByText("TEST-1")).toBeVisible();
        expect(panel.getByText("GBP 19.50")).toBeVisible();
        expect(panel.queryByRole("link")).toBeNull();
        expect(screen.getByText("£0.00")).toBeVisible();
        expect(screen.getByText("No Amazon UK drafts yet")).toBeVisible();
        expect(screen.queryByText(/account access verified/)).toBeNull();
    });

    it("reports partial samples and missing values without inventing amounts or exposing stale data", async () => {
        open({ ...checked, listing: { ...checked.listing, price_minor: null, quantity: null }, errors: ["orders"] });
        expect(await screen.findByText(/Couldn’t load the sample orders/)).toBeVisible();
        expect(screen.getAllByText("Unavailable")).toHaveLength(2);
        expect(screen.queryByText("TEST-1")).toBeNull();
        request.mockRejectedValueOnce(new Error("private details")).mockResolvedValueOnce({
            amazon_sandbox: { ...empty, connection: false, checked_at: checked.checked_at, errors: ["connection"] },
        });
        const run = screen.getByRole("button", { name: "Run sandbox test" });
        fireEvent.click(run);
        expect(await screen.findByText(/Couldn’t run the sandbox test/)).toBeVisible();
        expect(screen.queryByText("Test mug")).toBeNull();
        expect(screen.queryByText(/private details/)).toBeNull();
        fireEvent.click(run);
        expect(await screen.findByText("Amazon sandbox connection failed.")).toBeVisible();
        expect(run).toBeEnabled();
    });

    it("labels previous results during a refresh and hides them after an invalid reply", async () => {
        open(checked);
        let finish!: (value: unknown) => void;
        request.mockReturnValueOnce(new Promise(resolve => { finish = resolve; }));
        fireEvent.click(await screen.findByRole("button", { name: "Run sandbox test" }));
        expect(screen.getByText(/Showing the previous samples/)).toBeVisible();
        expect(screen.getByText("Test mug")).toBeVisible();
        await act(async () => { finish({ amazon_sandbox: { connection: true, errors: ["private details"] } }); });
        expect(screen.getByText(/Couldn’t run the sandbox test/)).toBeVisible();
        expect(screen.queryByText("Test mug")).toBeNull();
        expect(screen.queryByText(/private details/)).toBeNull();
    });

    it("aborts a pending check when leaving Amazon", async () => {
        open(empty);
        let finish!: (value: unknown) => void;
        request.mockReturnValueOnce(new Promise(resolve => { finish = resolve; })).mockResolvedValueOnce({ ...response, view: "ebay-uk" });
        fireEvent.click(await screen.findByRole("button", { name: "Run sandbox test" }));
        const signal = request.mock.calls[1][1]?.signal;
        fireEvent.click(screen.getByRole("link", { name: "eBay UK" }));
        expect(await screen.findByText("No eBay UK drafts yet")).toBeVisible();
        expect(signal?.aborted).toBe(true);
        await act(async () => { finish({ amazon_sandbox: checked }); });
        expect(screen.queryByText("Test mug")).toBeNull();
    });

    it("requires server setup without accepting browser credentials", async () => {
        open({ ...empty, configured: false });
        expect(await screen.findByRole("button", { name: "Run sandbox test" })).toBeDisabled();
        expect(screen.queryByLabelText(/secret|token/i)).toBeNull();
    });

    it.each([["admin", "amazon-uk"], ["super_admin", "ebay-uk"]])("hides samples from %s on %s", async (role, view) => {
        open(checked, role, view);
        expect(await screen.findByText(/access is disabled/)).toBeVisible();
        expect(screen.queryByRole("region", { name: "Amazon sandbox" })).toBeNull();
        expect(screen.queryByText("TEST-1")).toBeNull();
    });
});
