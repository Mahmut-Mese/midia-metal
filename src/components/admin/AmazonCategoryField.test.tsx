import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { amazonCategories, amazonSuggestionTerms } from "@/lib/amazonCategories";
import { categoryIndex, findCategories } from "@/lib/ebayCategories";
import { AmazonCategoryField } from "./MarketplaceCategoryField";

const choices = categoryIndex(amazonCategories);
const name = "Stainless steel mesh filter for commercial kitchen extraction canopies";
afterEach(cleanup);

it("uses unique UK node IDs and ranks Midia product terms ahead of generic materials", () => {
    expect(new Set(choices.map(choice => choice.id)).size).toBe(choices.length);
    for (const row of choices) expect(row.id).toMatch(/^[1-9]\d{0,14}$/);
    for (const [title, id] of [
        [name, "1350624031"], ["Stainless steel baffle grease filters for kitchen extraction canopies", "1350624031"],
        ["Brushed stainless steel inset sink bowl with outer lip", "1938762031"],
        ["Rimless weld-in stainless steel sink bowl", "1938762031"],
        ["Single-phase axial extract fan", "49980089031"],
        ["Commercial stainless steel kitchen sink unit", "10256286031"],
        ["Stainless steel commercial kitchen worktable", "10256306031"],
        ["Brushed stainless steel sheets", "10257231031"],
        ["Fan speed controller", "10256315031"],
    ]) {
        expect(findCategories(choices, amazonSuggestionTerms(title), true).matches[0]?.id, title).toBe(id);
    }
});

it("suggests without changing an existing category, searches aliases and matches exact IDs", () => {
    const onChange = vi.fn();
    render(<AmazonCategoryField value="1938762031" productName={name} optional={false} onChange={onChange} />);
    fireEvent.click(screen.getByRole("button", { name: /Amazon UK category Kitchen sinks/ }));
    expect(screen.getByText("Suggested for " + name)).toBeVisible();
    expect(screen.queryByText("Stainless steel bars")).toBeNull();
    const search = screen.getByRole("searchbox", { name: "Search Amazon UK categories" });
    fireEvent.change(search, { target: { value: "baffle" } });
    expect(screen.getByText("Cooker hood filters")).toBeVisible();
    fireEvent.change(search, { target: { value: "135062403" } });
    expect(screen.getByText(/No matches/)).toBeVisible();
    fireEvent.change(search, { target: { value: "1350624031" } });
    expect(onChange).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: /Cooker hood filters.*1350624031/ }));
    expect(onChange).toHaveBeenCalledExactlyOnceWith("1350624031");
    expect(screen.queryByRole("dialog")).toBeNull();
});

it("keeps legacy values, supports manual choices, and allows clearing", () => {
    const onChange = vi.fn();
    render(<AmazonCategoryField value="Legacy filter" productName="" optional onChange={onChange} />);
    const open = screen.getByRole("button", { name: /Amazon UK category.*optional.*Legacy filter/ });
    fireEvent.click(open);
    fireEvent.click(screen.getByText("Enter category manually"));
    const field = screen.getByRole("textbox", { name: "Amazon UK category name or ID" });
    expect(field).toHaveValue("Legacy filter");
    fireEvent.change(field, { target: { value: " " } });
    expect(screen.getByRole("button", { name: "Use category" })).toBeDisabled();
    fireEvent.keyDown(field, { key: "Escape" });
    expect(onChange).not.toHaveBeenCalled();
    expect(open).toBeVisible();
    fireEvent.click(open);
    fireEvent.click(screen.getByText("Enter category manually"));
    fireEvent.change(screen.getByRole("textbox"), { target: { value: "0001234" } });
    expect(screen.getByRole("button", { name: "Use category" })).toBeDisabled();
    fireEvent.change(screen.getByRole("textbox"), { target: { value: "1234567890" } });
    fireEvent.click(screen.getByRole("button", { name: "Use category" }));
    expect(onChange).toHaveBeenLastCalledWith("1234567890");
    fireEvent.click(screen.getByRole("button", { name: "Clear category" }));
    expect(onChange).toHaveBeenLastCalledWith("");
});
