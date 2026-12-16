import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { MemoryRouter } from "react-router-dom";
import {
  getInbox,
  getUnreadCount,
  markAllNotificationsRead,
  markNotificationRead,
} from "../../Api/notificationApi";
import { NotificationProvider, useNotifications } from "../../context/NotificationContext";
import { ACCESS_TOKEN_KEY } from "../../Api/axios";
import { subscribeToForegroundPush } from "../../firebase/firebase";
import NotificationBellMenu from "./NotificationBellMenu";
import NotificationsPage from "./NotificationsPage";
import { useAuth } from "../../context/AuthContext";
import TraineeAnnouncements from "../../roles/trainee/pages/announcement/AnnouncmentPage";
import { getAnnouncementsTraineeApi } from "../../Api/Trainee/announcementApi";

vi.mock("../../Api/Trainee/announcementApi");

vi.mock("../../Api/notificationApi", () => ({
  getInbox: vi.fn(),
  getUnreadCount: vi.fn(),
  markNotificationRead: vi.fn(),
  markAllNotificationsRead: vi.fn(),
  registerNotificationTokenApi: vi.fn(),
  revokeNotificationTokenApi: vi.fn(),
}));

vi.mock("../../firebase/firebase", () => ({
  hasBrowserPush: vi.fn(() => false),
  requestForToken: vi.fn(),
  subscribeToForegroundPush: vi.fn(() => () => {}),
}));
vi.mock("../../context/AuthContext", () => ({ useAuth: vi.fn(() => ({ user: { roles: ["TRAINEE"] } })) }));

vi.mock("react-i18next", () => {
  const t = (key) => key;
  return { useTranslation: () => ({ t, i18n: { language: "en", dir: () => "ltr" } }) };
});

afterEach(() => {
  cleanup();
  localStorage.clear();
  vi.unstubAllGlobals();
  useAuth.mockReturnValue({ user: { roles: ["TRAINEE"] } });
});

const notification = {
  id: 1,
  title: "Task approved",
  description: "Training task",
  read: false,
  type: "task_feedback_added",
  metadata: { task_id: "9" },
};

function inbox(item) {
  return { data: [item], meta: { total: 1, current_page: 1, last_page: 1 } };
}

function BadgeCount() {
  const { unreadCount } = useNotifications();
  return <output data-testid="unread-count">{unreadCount}</output>;
}

const accessToken = `header.${btoa(JSON.stringify({ sub: 42 }))}.signature`;

function showInbox(entry = "/trainee/notification") {
  localStorage.setItem(ACCESS_TOKEN_KEY, accessToken);
  vi.stubGlobal("caches", {
    open: vi.fn(async () => ({ put: vi.fn(async () => {}) })),
    delete: vi.fn(async () => true),
  });
  render(
    <MemoryRouter initialEntries={[entry]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <NotificationProvider accessToken={accessToken} userId={42}>
        <BadgeCount />
        <NotificationsPage />
      </NotificationProvider>
    </MemoryRouter>
  );
}

it.each([
  ["/hr/trainees?tab=attendance#records", "/hr/trainees?tab=attendance#records"],
  [undefined, "/hr"],
  ["/hr/notification/4", "/hr"],
  ["/trainee/dashboard", "/hr"],
])("provides an in-app Back destination for inbox entry from %s", async (notificationsReturn, expected) => {
  getInbox.mockResolvedValue(inbox(notification));
  getUnreadCount.mockResolvedValue(1);
  showInbox({ pathname: "/hr/notification", state: { notificationsReturn } });
  expect(screen.getByRole("link", { name: "action.back" }).getAttribute("href")).toBe(expected);
  await screen.findByText("Task approved");
});

it("retries a failed inbox request and reconciles the list and bell after marking read", async () => {
  getInbox.mockRejectedValueOnce(new Error("Offline")).mockResolvedValueOnce(inbox(notification));
  getUnreadCount.mockResolvedValue(1);
  showInbox();

  fireEvent.click(await screen.findByRole("button", { name: "notificationsPage.retry" }));
  await screen.findByText("Task approved");
  expect(screen.getByRole("link", { name: "common:action.viewDetails" }).getAttribute("href"))
    .toBe("/trainee/tasks/details/9");

  getInbox.mockResolvedValue(inbox({ ...notification, read: true }));
  getUnreadCount.mockResolvedValue(0);
  markNotificationRead.mockResolvedValue({});
  fireEvent.click(screen.getByRole("button", { name: "notificationsPage.markRead" }));
  await waitFor(() => expect(screen.queryByRole("button", { name: "notificationsPage.markRead" })).toBeNull());
  expect(markNotificationRead).toHaveBeenCalledWith(1);
  expect(screen.getByTestId("unread-count").textContent).toBe("0");
});

it("opens the matching run from an HR completion notice", async () => {
  useAuth.mockReturnValue({ user: { roles: ["HR"] } });
  getUnreadCount.mockResolvedValue(1);
  getInbox.mockResolvedValue(inbox({
    ...notification,
    title: "Placement run ready",
    type: "matching_allocation_completed",
    metadata: { program_id: "5", run_id: 91 },
  }));
  showInbox();

  expect((await screen.findByRole("link", { name: "common:action.viewDetails" })).getAttribute("href"))
    .toBe("/hr/placements?program=5&run=91");
});

it("links HR directly to the submitted interview feedback", async () => {
  useAuth.mockReturnValue({ user: { roles: ["HR"] } });
  getUnreadCount.mockResolvedValue(1);
  getInbox.mockResolvedValue(inbox({
    ...notification,
    type: "interview_evaluated",
    metadata: { interview_id: 21 },
  }));
  showInbox();

  expect((await screen.findByRole("link", { name: "common:action.viewDetails" })).getAttribute("href"))
    .toBe("/hr/interviews?feedback=21");
});

it("ignores other recipients and duplicate push signals, and discards stale inbox results", async () => {
  let resolveOldResponse;
  getInbox.mockImplementationOnce(() => new Promise((resolve) => { resolveOldResponse = resolve; }))
    .mockResolvedValue(inbox({ ...notification, title: "Newer notification" }));
  getUnreadCount.mockResolvedValue(1);
  showInbox();

  const receivePush = subscribeToForegroundPush.mock.calls[0][0];
  act(() => receivePush({ recipient_id: "99", notification_id: "1" }));
  expect(getInbox).toHaveBeenCalledTimes(1);
  act(() => receivePush({ recipient_id: "42", notification_id: "1" }));
  await screen.findByText("Newer notification");
  act(() => receivePush({ recipient_id: "42", notification_id: "1" }));
  expect(getInbox).toHaveBeenCalledTimes(2);

  await act(async () => resolveOldResponse(inbox({ ...notification, title: "Stale notification" })));
  expect(screen.queryByText("Stale notification")).toBeNull();
});

it("retains the rendered list if refreshing fails and resolves a program date destination", async () => {
  getInbox.mockResolvedValue(inbox({ ...notification, type: "training_program.dates_changed" }));
  getUnreadCount.mockResolvedValue(1);
  showInbox();
  await screen.findByText("Task approved");
  expect(screen.getByRole("link", { name: "common:action.viewDetails" }).getAttribute("href")).toBe("/trainee/training-programs");

  getInbox.mockRejectedValue(new Error("Network error"));
  getUnreadCount.mockRejectedValue(new Error("Network error"));
  act(() => subscribeToForegroundPush.mock.calls[0][0]({ recipient_id: "42", notification_id: "47" }));
  await screen.findByRole("button", { name: "notificationsPage.retry" });
  expect(screen.getByText("Task approved")).toBeTruthy();
  expect(screen.getByTestId("unread-count").textContent).toBe("1");
});

it("refreshes the open trainee announcements after push, deletion and reconnect", async () => {
  getUnreadCount.mockResolvedValue(0);
  getAnnouncementsTraineeApi.mockResolvedValue({ data: [] });
  render(
    <NotificationProvider accessToken={accessToken} userId={42}>
      <TraineeAnnouncements />
    </NotificationProvider>
  );
  await screen.findByRole("region", { name: "announcements.listTitle" });
  const receivePush = subscribeToForegroundPush.mock.calls.at(-1)[0];
  const announcement = {
    id: 7, title: "New announcement", description: "Schedule",
    publisher: { name: "HR" }, announced_at: "2026-11-22 10:30",
  };
  getAnnouncementsTraineeApi.mockResolvedValue({ data: [announcement] });
  act(() => receivePush({ notification_id: "40", recipient_id: "42", type: "announcement" }));
  expect(await screen.findByText("New announcement")).toBeTruthy();

  getAnnouncementsTraineeApi.mockResolvedValue({ data: [{ ...announcement, title: "Updated announcement" }] });
  act(() => expect(receivePush({ notification_id: "41", recipient_id: "42", type: "announcement_sync" })).toBe(false));
  expect(await screen.findByText("Updated announcement")).toBeTruthy();

  getAnnouncementsTraineeApi.mockResolvedValue({ data: [] });
  act(() => receivePush({ notification_id: "42", recipient_id: "42", type: "announcement_sync" }));
  await waitFor(() => expect(screen.queryByText("Updated announcement")).toBeNull());

  getAnnouncementsTraineeApi.mockResolvedValue({ data: [announcement] });
  act(() => window.dispatchEvent(new Event("online")));
  expect(await screen.findByText("New announcement")).toBeTruthy();
});

it("omits the upper header and push bars while showing unread count on the unread tab only", async () => {
  getUnreadCount.mockResolvedValue(0);
  getInbox.mockResolvedValue({
    data: [{ ...notification, read: true }],
    meta: { total: 7, current_page: 1, last_page: 1 },
  });

  showInbox();
  await screen.findByText("Task approved");

  expect(screen.queryByRole("heading", { level: 1 })).toBeNull();
  expect(screen.queryByText("notificationsPage.subtitle")).toBeNull();
  expect(screen.queryByText("notificationsPage.totalCount")).toBeNull();
  expect(screen.queryByText("notificationsPage.pushTitle")).toBeNull();
  expect(screen.queryByRole("button", { name: "notificationsPage.enableBrowserPush" })).toBeNull();
  expect(screen.queryByRole("button", { name: "notificationsPage.disableBrowserPush" })).toBeNull();

  const allTab = screen.getByRole("tab", { name: "notificationsPage.tabs.all" });
  expect(allTab.textContent).toBe("notificationsPage.tabs.all");
  expect(screen.getByRole("tab", { name: "notificationsPage.tabs.action" }).textContent)
    .toBe("notificationsPage.tabs.action");
  expect(screen.getByRole("tab", { name: "notificationsPage.tabs.announcements" }).textContent)
    .toBe("notificationsPage.tabs.announcements");

  const unreadTab = screen.getByRole("tab", { name: /notificationsPage\.tabs\.unread/ });
  expect(within(unreadTab).getByText("0")).toBeTruthy();
});

it("groups notifications by Today, Yesterday, and Earlier, displays sender badge, and hides empty groups", async () => {
  const now = new Date();
  const todayIso = new Date(now.getFullYear(), now.getMonth(), now.getDate(), Math.max(0, now.getHours() - 1), 15).toISOString();
  const yesterdayIso = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1, 12, 0).toISOString();
  const earlierIso = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 4, 9, 30).toISOString();

  getUnreadCount.mockResolvedValue(1);
  getInbox.mockResolvedValue({
    data: [
      {
        id: 10,
        title: "Today Task",
        description: "Submit daily report",
        read: false,
        type: "task_assigned",
        notifier_name: "HR Team",
        created_at: todayIso,
      },
      {
        id: 11,
        title: "Yesterday Leave",
        description: "Leave approved",
        read: true,
        type: "vacation_request_decided",
        created_at: yesterdayIso,
      },
      {
        id: 12,
        title: "Older Announcement",
        description: "Orientation schedule",
        read: true,
        type: "announcement",
        created_at: earlierIso,
      },
    ],
    meta: { total: 3, current_page: 1, last_page: 1 },
  });

  showInbox();

  await screen.findByText("Today Task");
  expect(screen.getByRole("heading", { name: "notificationsPage.groups.today", level: 2 })).toBeTruthy();
  expect(screen.getByRole("heading", { name: "notificationsPage.groups.yesterday", level: 2 })).toBeTruthy();
  expect(screen.getByRole("heading", { name: "notificationsPage.groups.earlier", level: 2 })).toBeTruthy();
  expect(screen.getByText("HR Team")).toBeTruthy();
  expect(screen.queryByText(/Quick Triage Popover/i)).toBeNull();
  expect(getInbox).toHaveBeenCalledWith(1, expect.any(AbortSignal));
});

it("hides empty date group headers when only one group has items", async () => {
  const now = new Date();
  const todayIso = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 10, 0).toISOString();

  getUnreadCount.mockResolvedValue(0);
  getInbox.mockResolvedValue({
    data: [{ id: 21, title: "Only Today", description: "Fresh notice", read: true, type: "announcement", created_at: todayIso }],
    meta: { total: 1, current_page: 1, last_page: 1 },
  });

  showInbox();
  await screen.findByText("Only Today");
  expect(screen.getByRole("heading", { name: "notificationsPage.groups.today", level: 2 })).toBeTruthy();
  expect(screen.queryByRole("heading", { name: "notificationsPage.groups.yesterday", level: 2 })).toBeNull();
  expect(screen.queryByRole("heading", { name: "notificationsPage.groups.earlier", level: 2 })).toBeNull();
});

it("switches tabs, resets page to 1, applies client-side fallback filtering, and supports pagination", async () => {
  const mixedItems = [
    { id: 1, title: "Unread Task", description: "Finish module", read: false, type: "task_assigned" },
    { id: 2, title: "General Update", description: "Town hall", read: true, type: "announcement" },
  ];

  getUnreadCount.mockResolvedValue(1);
  getInbox.mockResolvedValue({
    data: mixedItems,
    meta: { total: 15, current_page: 1, last_page: 2 },
  });

  showInbox();
  await screen.findByText("Unread Task");
  expect(screen.getByText("General Update")).toBeTruthy();

  getInbox.mockResolvedValue({
    data: mixedItems,
    meta: { total: 15, current_page: 2, last_page: 2 },
  });
  fireEvent.click(screen.getByRole("button", { name: "2" }));
  await waitFor(() => expect(getInbox).toHaveBeenLastCalledWith(2, expect.any(AbortSignal)));

  const actionTab = screen.getByRole("tab", { name: "notificationsPage.tabs.action" });
  fireEvent.click(actionTab);
  await waitFor(() =>
    expect(getInbox).toHaveBeenLastCalledWith(1, expect.any(AbortSignal), { filter: "action" }),
  );
  expect(screen.getByText("Unread Task")).toBeTruthy();
  expect(screen.queryByText("General Update")).toBeNull();

  const announcementsTab = screen.getByRole("tab", { name: "notificationsPage.tabs.announcements" });
  fireEvent.click(announcementsTab);
  await waitFor(() =>
    expect(getInbox).toHaveBeenLastCalledWith(1, expect.any(AbortSignal), { filter: "announcements" }),
  );
  expect(screen.queryByText("Unread Task")).toBeNull();
  expect(screen.getByText("General Update")).toBeTruthy();

  const unreadTab = screen.getByRole("tab", { name: /notificationsPage\.tabs\.unread/ });
  expect(within(unreadTab).getByText("1")).toBeTruthy();
  fireEvent.click(unreadTab);
  await waitFor(() =>
    expect(getInbox).toHaveBeenLastCalledWith(1, expect.any(AbortSignal), { filter: "unread" }),
  );
  expect(screen.getByText("Unread Task")).toBeTruthy();
  expect(screen.queryByText("General Update")).toBeNull();
});

it("debounces search queries, filters client-side, clears search, and shows filtered empty state", async () => {
  const items = [
    { id: 1, title: "Interview Scheduled", description: "Room 204", read: false, type: "interview" },
    { id: 2, title: "System Announcement", description: "Maintenance window", read: true, type: "announcement" },
  ];

  getUnreadCount.mockResolvedValue(1);
  getInbox.mockResolvedValue({
    data: items,
    meta: { total: 2, current_page: 1, last_page: 1 },
  });

  showInbox();
  await screen.findByText("Interview Scheduled");

  const searchBox = screen.getByRole("searchbox", { name: "notificationsPage.searchPlaceholder" });
  fireEvent.change(searchBox, { target: { value: "Interview" } });

  await waitFor(() =>
    expect(getInbox).toHaveBeenLastCalledWith(1, expect.any(AbortSignal), { search: "Interview" }),
  );
  expect(screen.getByText("Interview Scheduled")).toBeTruthy();
  expect(screen.queryByText("System Announcement")).toBeNull();

  fireEvent.change(searchBox, { target: { value: "NoSuchMatch" } });
  await waitFor(() =>
    expect(getInbox).toHaveBeenLastCalledWith(1, expect.any(AbortSignal), { search: "NoSuchMatch" }),
  );
  expect(await screen.findByText("notificationsPage.emptyFilteredTitle")).toBeTruthy();

  fireEvent.click(screen.getByRole("button", { name: "searchFilter.clearSearch" }));
  await waitFor(() => expect(getInbox).toHaveBeenLastCalledWith(1, expect.any(AbortSignal)));
  expect(screen.getByText("System Announcement")).toBeTruthy();

  fireEvent.change(searchBox, { target: { value: "MissingItem" } });
  expect(await screen.findByText("notificationsPage.emptyFilteredTitle")).toBeTruthy();
  fireEvent.click(screen.getByRole("button", { name: "common:action.reset" }));
  await waitFor(() => expect(getInbox).toHaveBeenLastCalledWith(1, expect.any(AbortSignal)));
  expect(screen.getByText("Interview Scheduled")).toBeTruthy();
});

it("marks all notifications read and disables markAllRead when unreadCount is 0", async () => {
  getUnreadCount.mockResolvedValue(2);
  getInbox.mockResolvedValue(inbox(notification));
  markAllNotificationsRead.mockResolvedValue({});

  showInbox();
  const markAllBtn = await screen.findByRole("button", { name: "notificationsPage.markAllRead" });
  await waitFor(() => expect(markAllBtn.disabled).toBe(false));

  getUnreadCount.mockResolvedValue(0);
  getInbox.mockResolvedValue(inbox({ ...notification, read: true }));
  fireEvent.click(markAllBtn);

  await waitFor(() => expect(markAllNotificationsRead).toHaveBeenCalledTimes(1));
  await waitFor(() => expect(markAllBtn.disabled).toBe(true));
});

it("shows a foreground push at the bell once and keeps silent syncs and opted-out pushes quiet", async () => {
  getUnreadCount.mockResolvedValue(1);
  render(
    <MemoryRouter>
      <NotificationProvider userId={42}>
        <NotificationBellMenu basePath="/trainee" />
      </NotificationProvider>
    </MemoryRouter>
  );
  const receive = subscribeToForegroundPush.mock.calls.at(-1)[0];
  const push = { recipient_id: "42", notification_id: "7", inbox_path: "/trainee/notification/7" };
  await act(async () => { expect(receive(push)).toBe(false); });
  const link = screen.getByRole("link", { name: "hr:notificationsPage.newNotification" });
  expect(link.getAttribute("href")).toBe(push.inbox_path);
  fireEvent.animationEnd(link.parentElement);
  fireEvent.click(screen.getByRole("button", { name: "common:action.close" }));
  expect(screen.queryByRole("link")).toBeNull();

  await act(async () => {
    receive(push);
    receive({ ...push, notification_id: "8", type: "announcement_sync" });
    localStorage.setItem("syriatel-tms:push-disabled:42", "1");
    receive({ ...push, notification_id: "9" });
  });
  expect(screen.queryByRole("link")).toBeNull();
});
