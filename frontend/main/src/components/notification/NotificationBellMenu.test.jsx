import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, expect, it, vi } from "vitest";
import { getInbox } from "../../Api/notificationApi";
import { useNotifications } from "../../context/NotificationContext";
import NotificationBellMenu from "./NotificationBellMenu";

vi.mock("../../Api/notificationApi");
vi.mock("../../context/NotificationContext");
vi.mock("../../context/AuthContext", () => ({ useAuth: () => ({ user: { roles: ["HR"] } }) }));
vi.mock("react-i18next", () => {
  const t = (key) => key;
  return { useTranslation: () => ({ t, i18n: { language: "en", dir: () => "ltr" } }) };
});

afterEach(() => {
  cleanup();
  vi.resetAllMocks();
});

function openBell(unreadCount) {
  useNotifications.mockReturnValue({ unreadCount });
  render(<MemoryRouter><NotificationBellMenu basePath="/hr" /></MemoryRouter>);
  fireEvent.click(screen.getByRole("button", { name: /notificationsPage.bellLabel/ }));
}

const tab = (name) => within(screen.getByRole("dialog")).getByRole("tab", {
  name: new RegExp(`notificationsPage.tabs.${name}`),
});

it("opens Unread when the inbox has unread notifications, even with a stale zero badge", async () => {
  getInbox.mockResolvedValue({ data: [{ id: 1, title: "Unread item", read: false }] });
  openBell(0);

  await screen.findByText("Unread item");
  expect(tab("unread").getAttribute("aria-selected")).toBe("true");
  expect(screen.getByRole("button", { name: "hr:notificationsPage.markAllRead" }).disabled).toBe(false);
  expect(getInbox).toHaveBeenCalledTimes(1);
  expect(getInbox).toHaveBeenCalledWith(1, expect.any(AbortSignal), { limit: 5, filter: "unread" });
});

it("falls back to All when Unread is empty and respects a manual tab choice", async () => {
  getInbox.mockImplementation(async (_page, _signal, { filter }) => ({
    data: filter === "unread" ? [] : [{ id: 2, title: "Read item", read: true }],
  }));
  openBell(3);

  await screen.findByText("Read item");
  expect(tab("all").getAttribute("aria-selected")).toBe("true");
  fireEvent.click(tab("unread"));
  await screen.findByText("hr:notificationsPage.emptyUnreadTitle");
  expect(tab("unread").getAttribute("aria-selected")).toBe("true");

  fireEvent.click(tab("all"));
  await screen.findByText("Read item");
  const toggle = screen.getByRole("button", { name: /notificationsPage.bellLabel/ });
  fireEvent.click(toggle);
  getInbox.mockResolvedValueOnce({ data: [{ id: 3, title: "New unread item", read: false }] });
  fireEvent.click(toggle);
  await screen.findByText("New unread item");
  expect(tab("unread").getAttribute("aria-selected")).toBe("true");
});
