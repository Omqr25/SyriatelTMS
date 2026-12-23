import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { LayoutDashboard } from "lucide-react";
import AppShell from "./AppShell";
import i18n from "../../i18n";
import { getProfilePhoto, PROFILE_PHOTO_CHANGED } from "../../features/account/accountApi";

vi.mock("../../features/account/accountApi");

vi.mock("../../context/AuthContext", () => ({
  useAuth: () => ({ user: { sub: 1 }, token: "test-token", logout: vi.fn() }),
}));
vi.mock("../../context/NotificationContext", () => ({
  NotificationProvider: ({ children }) => children,
}));
vi.mock("../notification/NotificationBellMenu", () => ({ default: () => <button>Notifications</button> }));

function mount(role, path = "dashboard") {
  const basePath = "/" + role.toLowerCase();
  const module = { role, basePath, nav: [
    { path: "dashboard", labelKey: "hr:nav.dashboard", icon: LayoutDashboard },
    { path: "other", labelKey: "hr:nav.announcements", icon: LayoutDashboard },
  ] };
  return render(<MemoryRouter initialEntries={[`${basePath}/${path}`]} future={{
    v7_startTransition: true, v7_relativeSplatPath: true,
  }}><Routes><Route path={basePath} element={<AppShell module={module} />}>
    <Route path="dashboard" element={<p>Dashboard content</p>} />
    <Route path="other" element={<p>Other content</p>} />
  </Route></Routes></MemoryRouter>);
}

const sidebar = () => document.getElementById("staff-sidebar");
const toggle = () => document.querySelector('[aria-controls="staff-sidebar"]');
const close = () => within(sidebar()).getByRole("button", { name: /close menu/i });

beforeEach(() => {
  getProfilePhoto.mockReset().mockResolvedValue(null);
  return i18n.changeLanguage("en");
});

afterEach(() => {
  cleanup();
  localStorage.clear();
  vi.unstubAllGlobals();
});

it.each(["HR", "SUPERVISOR", "TRAINEE"])("keeps the %s bell beside Settings", role => {
  mount(role);
  const bell = screen.getByRole("button", { name: "Notifications" });
  expect(bell.nextElementSibling?.getAttribute("href")).toBe(`/${role.toLowerCase()}/settings`);
});

it.each(["HR", "SUPERVISOR", "TRAINEE"])("persists the desktop sidebar preference for %s", (role) => {
  const page = mount(role);
  expect(sidebar().hasAttribute("inert")).toBe(false);
  fireEvent.click(close());
  expect(sidebar().hasAttribute("inert")).toBe(true);
  expect(document.activeElement).toBe(toggle());
  page.unmount();

  mount(role, "other");
  expect(screen.getByText("Other content")).toBeTruthy();
  expect(sidebar().hasAttribute("inert")).toBe(true);
  expect(toggle().getAttribute("aria-expanded")).toBe("false");
  fireEvent.click(toggle());
  expect(sidebar().hasAttribute("inert")).toBe(false);
  expect(document.activeElement).toBe(close());
});

it("keeps the mobile drawer transient across navigation and breakpoint changes", () => {
  localStorage.setItem("syriatel:desktop-sidebar-hidden", "true");
  let onChange;
  const media = {
    matches: true,
    addEventListener: (_, listener) => { onChange = listener; },
    removeEventListener: vi.fn(),
  };
  vi.stubGlobal("matchMedia", () => media);
  mount("HR");
  fireEvent.click(toggle());
  expect(toggle().getAttribute("aria-expanded")).toBe("true");
  fireEvent.click(within(sidebar()).getByRole("link", { name: "Announcements" }));
  expect(screen.getByText("Other content")).toBeTruthy();
  expect(toggle().getAttribute("aria-expanded")).toBe("false");
  fireEvent.click(toggle());
  act(() => { media.matches = false; onChange(); });
  expect(sidebar().hasAttribute("inert")).toBe(true);
  expect(localStorage.getItem("syriatel:desktop-sidebar-hidden")).toBe("true");
});

it("isolates the drawer, wraps focus and restores the trigger on Escape and reselection", () => {
  vi.stubGlobal("matchMedia", () => ({ matches: true, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
  mount("HR");
  fireEvent.click(toggle());
  expect(document.activeElement).toBe(close());
  expect(screen.getByRole("dialog")).toBe(sidebar());
  const frame = document.querySelector("[data-page-scroll-frame]");
  expect(frame.hasAttribute("inert")).toBe(true);
  const first = sidebar().querySelector("a");
  const last = sidebar().lastElementChild;
  first.focus();
  fireEvent.keyDown(first, { key: "Tab", shiftKey: true });
  expect(document.activeElement).toBe(last);
  fireEvent.keyDown(last, { key: "Tab" });
  expect(document.activeElement).toBe(first);
  fireEvent.keyDown(first, { key: "Escape" });
  expect(frame.hasAttribute("inert")).toBe(false);
  expect(document.activeElement).toBe(toggle());
  fireEvent.click(toggle());
  fireEvent.click(within(sidebar()).getByRole("link", { name: "Dashboard" }));
  expect(document.activeElement).toBe(toggle());
});

it("keeps the photo at the end of the trainee header across routes and reloads it after edits", async () => {
  const avatar = new Blob(["photo"], { type: "image/webp" });
  getProfilePhoto.mockResolvedValue(avatar);
  const create = vi.fn().mockReturnValueOnce("blob:original").mockReturnValueOnce("blob:replacement");
  const revoke = vi.fn();
  vi.stubGlobal("URL", class extends URL {
    static createObjectURL = create;
    static revokeObjectURL = revoke;
  });
  const page = mount("TRAINEE");
  const bell = screen.getByRole("button", { name: "Notifications" });
  const photo = await screen.findByRole("img", { name: i18n.t("account:photo.alt") });
  expect(bell.nextElementSibling.nextElementSibling.contains(photo)).toBe(true);
  expect(photo.getAttribute("src")).toBe("blob:original");
  expect(getProfilePhoto).toHaveBeenCalledWith("test-token", expect.any(AbortSignal), "thumbnail");

  fireEvent.click(within(sidebar()).getByRole("link", { name: "Announcements" }));
  expect(screen.getByRole("img", { name: i18n.t("account:photo.alt") })).toBe(photo);
  expect(getProfilePhoto).toHaveBeenCalledTimes(1);

  act(() => window.dispatchEvent(new Event(PROFILE_PHOTO_CHANGED)));
  expect((await screen.findByRole("img", { name: i18n.t("account:photo.alt") })).getAttribute("src")).toBe("blob:replacement");
  expect(revoke).toHaveBeenCalledWith("blob:original");

  getProfilePhoto.mockResolvedValue(null);
  await act(async () => window.dispatchEvent(new Event(PROFILE_PHOTO_CHANGED)));
  expect(screen.queryByRole("img", { name: i18n.t("account:photo.alt") })).toBeNull();
  expect(revoke).toHaveBeenCalledWith("blob:replacement");
  page.unmount();

  getProfilePhoto.mockClear();
  mount("HR");
  expect(getProfilePhoto).not.toHaveBeenCalled();
});
