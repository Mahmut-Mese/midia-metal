import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, expect, it } from "vitest";
import PalletwaysFuelReview from "./PalletwaysFuelReview";

afterEach(cleanup);

const estimate = {
  fuel_policy: "merchant_estimate",
  fuel_basis: "base_carriage",
  fuel_basis_amount: 64.5,
  fuel_percent: 10,
  fuel: 6.45,
};

it("shows the saved carrier breakdown and keeps the invoice comparison local to this order", () => {
  const quote = { ...estimate, fuel_source: "Private depot message" };
  const { rerender } = render(<PalletwaysFuelReview key={1} breakdown={quote} />);
  const view = screen.getByRole("region", { name: "Palletways fuel" });
  expect(view).toHaveTextContent("Merchant estimate");
  expect(view).toHaveTextContent("10% of £64.50 for carriage only");
  expect(view).toHaveTextContent("£6.45");
  expect(view).not.toHaveTextContent(quote.fuel_source);

  fireEvent.click(screen.getByText("Compare with depot invoice"));
  const input = screen.getByLabelText(/Invoiced fuel/);
  const compare = (value: string) => fireEvent.change(input, { target: { value } });
  compare("6.46");
  expect(screen.getByRole("status")).toHaveTextContent("£0.01 above");
  compare("6.45");
  expect(screen.getByRole("status")).toHaveTextContent("matches");
  compare("0");
  expect(screen.getByRole("status")).toHaveTextContent("£6.45 below");
  for (const bad of ["-2", "6.451", "6e1", "NaN"]) {
    compare(bad);
    expect(screen.getByRole("status")).toHaveTextContent("two decimal places");
  }
  expect(quote).toMatchObject(estimate);
  rerender(<PalletwaysFuelReview key={2} breakdown={quote} />);
  expect(screen.getByLabelText(/Invoiced fuel/)).toHaveValue("");
});

it("distinguishes a confirmed rate on carriage plus tail-lift from included fuel", () => {
  const { rerender } = render(<PalletwaysFuelReview breakdown={{
    fuel_policy: "confirmed_carrier_percentage", fuel_basis: "carriage_and_tail_lift",
    fuel_basis_amount: 69.5, fuel_percent: 12.5, fuel: 8.69,
  }} />);
  expect(screen.getByText("Depot-confirmed rate")).toBeInTheDocument();
  expect(screen.getByText("12.5% of £69.50 for carriage and tail-lift")).toBeInTheDocument();
  expect(screen.getByText("£8.69")).toBeInTheDocument();

  rerender(<PalletwaysFuelReview breakdown={{
    fuel_policy: "included_in_tariff", fuel_basis: "included",
    fuel_basis_amount: 0, fuel_percent: 0, fuel: 0,
  }} />);
  expect(screen.getByText("Included in tariff")).toBeInTheDocument();
  expect(screen.getByText("£0.00")).toBeInTheDocument();
  expect(screen.queryByText(/% of/)).not.toBeInTheDocument();
});

it("does not guess a rate for missing, legacy or invalid quotes", () => {
  const { container, rerender } = render(<PalletwaysFuelReview />);
  expect(container).toBeEmptyDOMElement();
  for (const override of [
    { fuel_policy: "unknown" }, { fuel_policy: "included_in_tariff" }, { fuel: NaN },
    { fuel_basis: "unknown" }, { fuel_basis_amount: undefined }, { fuel_percent: -1 },
  ]) {
    rerender(<PalletwaysFuelReview breakdown={{ ...estimate, ...override }} />);
    expect(container).toBeEmptyDOMElement();
  }
});
