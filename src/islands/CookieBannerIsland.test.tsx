import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { chooseConsent, shoppingAccepted } from "@/lib/shoppingAttribution";
import { analyticsAccepted } from "@/lib/siteMeasurement";
import CookieBannerIsland from "./CookieBannerIsland";

const open = () => act(() => { window.dispatchEvent(new Event("cookie-settings")); });
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
  localStorage.clear();
  sessionStorage.clear();
});

it("keeps the existing Shopping controls when analytics is unavailable", () => {
  render(<CookieBannerIsland />);
  open();
  expect(screen.queryByText(/Google Analytics/)).not.toBeInTheDocument();
  fireEvent.click(screen.getByText("Accept All"));
  expect(shoppingAccepted()).toBe(true);
  expect(localStorage.getItem("midia_analytics_v1")).toBeNull();
});

it("keeps Shopping and analytics independent and lets the visitor withdraw later", () => {
  vi.stubEnv("PROD", true);
  vi.stubEnv("PUBLIC_SITE_ANALYTICS", "enabled");
  vi.stubEnv("PUBLIC_GA4_MEASUREMENT_ID", "G-" + "X".repeat(10));
  vi.stubGlobal("location", new URL("https://midiametal.com/contact"));
  chooseConsent(true);
  render(<CookieBannerIsland />);
  open();
  const shopping = screen.getByLabelText(/Google Shopping sales/);
  const analytics = screen.getByLabelText(/Google Analytics/);
  expect(shopping).toBeChecked();
  expect(analytics).not.toBeChecked();
  fireEvent.click(shopping);
  fireEvent.click(analytics);
  fireEvent.click(screen.getByText("Save preferences"));
  expect(shoppingAccepted()).toBe(false);
  expect(analyticsAccepted()).toBe(true);
  open();
  expect(screen.getByLabelText(/Google Analytics/)).toBeChecked();
  fireEvent.click(screen.getByText("Decline"));
  expect(analyticsAccepted()).toBe(false);
  expect(shoppingAccepted()).toBe(false);
});
