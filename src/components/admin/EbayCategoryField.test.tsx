import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { afterEach, expect, it, vi } from "vitest";
import { apiFetch } from "@/lib/api";
import { categoryIndex, findCategories } from "@/lib/ebayCategories";
import EbayCategoryField from "./EbayCategoryField";

vi.mock("@/lib/api", () => ({ apiFetch: vi.fn() }));
const tree = { stale: false, categories: [
    { name: "Business, Office & Industrial", children: [
        { name: "HVAC & Refrigeration", children: [{ id: "53297", name: "HVAC & Refrigeration: Fans & Blowers" }] },
        { name: "Electronic Components", children: [{ id: "65489", name: "Electronic Component Fans" }] },
        { name: "Commercial Kitchen Equipment", children: [{ id: "258633", name: "Commercial Exhaust Fans" }] },
    ] },
    { name: "Home, Furniture & DIY", children: [{ id: "122909", name: "Extractor Fans" }] },
] };
const productName = "Fläkt Woods axial extract fan";
afterEach(() => { cleanup(); vi.resetAllMocks(); });

function editor(value = "") {
    const change = vi.fn();
    render(<QueryClientProvider client={new QueryClient()}>
        <EbayCategoryField enabled={false} productName={productName} value={value} optional={false} onChange={change} />
    </QueryClientProvider>);
    expect(apiFetch).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: /eBay UK category/ }));
    return change;
}

it("matches UK categories by title, path, partial name or exact ID and never suggests a parent", () => {
    const index = categoryIndex(tree);
    expect(findCategories(index, productName, true).matches.slice(0, 3).map(x => x.id)).toContain("53297");
    expect(findCategories(index, "industrial fan").matches.map(x => x.id)).toEqual(["258633", "53297", "65489"]);
    expect(findCategories(index, "blow").matches).toEqual([index[0]]);
    expect(findCategories(index, "122909").matches).toEqual([index[3]]);
    expect(findCategories(index, "12290").matches).toEqual([]);
    expect(findCategories(index, "HVAC & unidentified").related).toBe(true);
});

it("suggests categories without changing an existing choice and searches locally", async () => {
    vi.mocked(apiFetch).mockResolvedValue({ ...tree, stale: true });
    const change = editor("122909");
    expect(await screen.findByText("Suggested for " + productName)).toBeVisible();
    expect(screen.getByText(/last saved UK category list/)).toBeVisible();
    const search = screen.getByRole("searchbox");
    fireEvent.change(search, { target: { value: "missing" } });
    expect(screen.getByText(/No matches/)).toBeVisible();
    fireEvent.change(search, { target: { value: "industrial fan" } });
    expect(screen.getByText("Business, Office & Industrial › HVAC & Refrigeration")).toBeVisible();
    expect(apiFetch).toHaveBeenCalledTimes(1);
    expect(apiFetch).toHaveBeenCalledWith("/admin/sales-channels/ebay-uk/categories", { signal: expect.anything() });
    fireEvent.keyDown(search, { key: "Escape" });
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(screen.getByRole("button", { name: /eBay UK category Extractor Fans/ })).toBeVisible();
    expect(change).not.toHaveBeenCalled();
    fireEvent.click(screen.getByText("Clear category"));
    expect(change).toHaveBeenCalledWith("");
});

it("can browse back and select only a final category", async () => {
    vi.mocked(apiFetch).mockResolvedValue(tree);
    const change = editor();
    fireEvent.click(await screen.findByRole("button", { name: "Home, Furniture & DIY" }));
    fireEvent.click(screen.getByRole("button", { name: /Back/ }));
    fireEvent.click(screen.getByRole("button", { name: "Business, Office & Industrial" }));
    fireEvent.click(screen.getByRole("button", { name: "HVAC & Refrigeration" }));
    expect(change).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: /Fans & Blowers/ }));
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(change).toHaveBeenCalledWith("53297");
});

it("preserves the saved ID when the tree is unavailable and allows a retry", async () => {
    vi.mocked(apiFetch).mockRejectedValueOnce(new Error("unavailable")).mockResolvedValueOnce(tree);
    const change = editor("53297");
    expect(await screen.findByRole("alert")).toHaveTextContent("unavailable");
    fireEvent.click(screen.getByText("Try again"));
    await screen.findByRole("button", { name: /Fans & Blowers/ });
    fireEvent.click(screen.getByLabelText("Close category chooser"));
    expect(screen.getByRole("button", { name: /eBay UK category HVAC/ })).toBeVisible();
    expect(change).not.toHaveBeenCalled();
});
