import buttonStyles from "../../../components/ui/Button.module.css";
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, expect, it, vi } from "vitest";
import { getEvaluationFormApi, getMyTraineesApi, getSupervisorEvaluationRosterApi, getReevaluationRequestsApi, rejectReevaluationApi } from "../../../Api/SupervisorApi/supervisorApi";
import i18n from "../../../i18n";
import AppRouter from "../../../routes/AppRouter";

vi.mock("../../../context/AuthContext", () => ({
  useAuth: () => ({ user: { sub: 1, roles: ["SUPERVISOR"] } }),
}));
vi.mock("../../../context/NotificationContext", () => ({
  NotificationProvider: ({ children }) => children,
  useNotifications: () => ({ unreadCount: 0 }),
}));
vi.mock("../../../Api/SupervisorApi/supervisorApi", async (importOriginal) => ({
  ...await importOriginal(),
  getEvaluationFormApi: vi.fn(),
  getMyTraineesApi: vi.fn(),
  getSupervisorEvaluationRosterApi: vi.fn(),
  getReevaluationRequestsApi: vi.fn(),
  rejectReevaluationApi: vi.fn(),
}));

const saved = { overall_rating: "4.00", score: "80.00", potential_for_hiring: true, description: "Saved notes" };
const trainees = [
  { id: 1, name: "Saved Intern", email: "saved@example.test", supervisor: "Test Supervisor", department: "Engineering", evaluation: saved },
  { id: 2, name: "New Intern", email: "new@example.test", evaluation: null, evaluation_eligibility: { allowed: true } },
];
const request = { id: 9, trainee: trainees[0], reason: "Please review my evaluation.", status: "pending", actionable: true, created_at: "2026-12-01T10:00:00Z", evaluation: saved };

afterEach(() => {
  cleanup();
  vi.resetAllMocks();
  vi.unstubAllGlobals();
});

async function open(path, { roster = trainees, requests = [request] } = {}) {
  await i18n.changeLanguage("en");
  getMyTraineesApi.mockResolvedValue({ data: trainees });
  getSupervisorEvaluationRosterApi.mockResolvedValue({ data: roster });
  getReevaluationRequestsApi.mockResolvedValue({ data: requests });
  getEvaluationFormApi.mockImplementation(async (id, reevaluation) => ({
    data: { criteria: [], request_reason: reevaluation ? request.reason : undefined },
  }));
  render(<MemoryRouter initialEntries={[path]}><AppRouter /></MemoryRouter>);
}

it("shows evaluation actions and opens the initial editor from the unified page", async () => {
  await open("/supervisor/evaluations");
  const tabs = screen.getAllByRole("tab");
  expect(tabs).toHaveLength(2);
  expect(tabs[0].getAttribute("aria-selected")).toBe("true");
  await screen.findByText("4.00 / 5");
  expect(screen.getByText("saved@example.test")).toBeTruthy();
  expect(screen.queryByRole("columnheader", { name: "Training Program" })).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "View details: Saved Intern" }));
  const detail = screen.getByRole("dialog");
  expect(within(detail).getByText("Saved notes")).toBeTruthy();
  fireEvent.click(within(detail).getByRole("button", { name: "Close" }));
  fireEvent.click(screen.getByRole("button", { name: "Evaluate" }));
  await screen.findByRole("heading", { name: "Talent Development Program Evaluation" });
  expect(getEvaluationFormApi).toHaveBeenCalledWith("2", false, "en", expect.any(AbortSignal));
  fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
  expect(screen.getByRole("tab", { name: "Evaluation" }).getAttribute("aria-selected")).toBe("true");
});

it("shows the pending count and request details, and returns to the re-evaluation tab from its editor", async () => {
  await open("/supervisor/evaluations");
  const reevalTab = await screen.findByRole("tab", { name: /Re-evaluation 1/ });
  fireEvent.keyDown(screen.getByRole("tab", { name: "Evaluation" }), { key: "ArrowRight" });
  expect(reevalTab.getAttribute("aria-selected")).toBe("true");
  expect(document.activeElement).toBe(reevalTab);
  const panel = screen.getByRole("tabpanel");
  expect(within(panel).getByText(request.reason)).toBeTruthy();
  expect(within(panel).getByText("Pending")).toBeTruthy();
  expect(panel.querySelector("time").dateTime).toBe(request.created_at);
  expect(within(panel).queryByRole("button", { name: /reject/i })).toBeNull();
  expect(within(panel).getByText("4.00 / 5")).toBeTruthy();
  const reviewButton = within(panel).getByRole("button", { name: "Review Request" });
  expect(reviewButton.classList.contains(buttonStyles.info)).toBe(true);
  fireEvent.click(reviewButton);
  const review = screen.getByRole("dialog", { name: "Review Request" });
  expect(within(review).getByText(request.reason)).toBeTruthy();
  expect(within(review).getByText("Saved notes")).toBeTruthy();
  expect(review.querySelector("time").dateTime).toBe(request.created_at);
  fireEvent.click(within(review).getByRole("button", { name: "Approve & Re-evaluate" }));
  expect(rejectReevaluationApi).not.toHaveBeenCalled();
  expect(await screen.findByText(request.reason)).toBeTruthy();
  expect(getEvaluationFormApi).toHaveBeenCalledWith("9", true, "en", expect.any(AbortSignal));
  fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
  expect(screen.getByRole("tab", { name: /Re-evaluation/ }).getAttribute("aria-selected")).toBe("true");
});

it("opens the re-evaluation tab from the legacy notification URL", async () => {
  await open("/supervisor/re-evaluations");
  expect(await screen.findByText(request.reason)).toBeTruthy();
  expect(screen.queryByRole("link", { name: /revaluation/i })).toBeNull();
  expect(screen.getByRole("link", { name: "Evaluations" }).getAttribute("aria-current")).toBe("page");
});

it("keeps the original trainee details without any evaluation content", async () => {
  await open("/supervisor/trainees");
  const table = await screen.findByRole("table");
  expect(await within(table).findByText("Engineering")).toBeTruthy();
  expect(within(table).getByText("saved@example.test")).toBeTruthy();
  expect(within(table).getByText("Test Supervisor")).toBeTruthy();
  expect(within(table).getAllByRole("columnheader")).toHaveLength(6);
  expect(within(table.querySelector("tbody")).queryByRole("button")).toBeNull();
  expect(within(table).queryByText(/80|4\.00|evaluat/i)).toBeNull();
  expect(getReevaluationRequestsApi).not.toHaveBeenCalled();
});

it("requires a reason to reject, refreshes the count, and reviews resolved requests read-only", async () => {
  await open("/supervisor/evaluations?tab=reevaluation");
  fireEvent.click(await screen.findByRole("button", { name: "Review Request" }));
  const review = screen.getByRole("dialog", { name: "Review Request" });
  fireEvent.click(within(review).getByRole("button", { name: "Reject" }));
  const confirm = within(review).getByRole("button", { name: "Confirm rejection" });
  expect(confirm.disabled).toBe(true);
  fireEvent.change(within(review).getByRole("textbox", { name: "Rejection reason" }), { target: { value: "  Previous rating stands.  " } });
  rejectReevaluationApi.mockResolvedValue({});
  getReevaluationRequestsApi.mockResolvedValue({
    data: [
      { ...request, status: "rejected", actionable: false, decision_note: "Previous rating stands." },
      { ...request, id: 10, status: "accepted", actionable: false, evaluation: { ...saved, description: "Current saved result" } },
      { ...request, id: 11, status: "rejected", actionable: false, evaluation: { ...saved, overall_rating: null, score: "68.50" } },
    ],
  });
  fireEvent.click(confirm);
  await screen.findByText("Accepted");
  expect(rejectReevaluationApi).toHaveBeenCalledWith(9, "Previous rating stands.", "en");
  expect(getReevaluationRequestsApi).toHaveBeenCalledTimes(2);
  expect(screen.getByRole("tab", { name: "Re-evaluation", exact: true })).toBeTruthy();
  for (const [index, notes] of [[0, "Saved notes"], [1, "Current saved result"], [2, "Saved notes"]]) {
    const details = screen.getAllByRole("button", { name: "View details", exact: true })[index];
    expect(details.classList.contains(buttonStyles.secondary)).toBe(true);
    fireEvent.click(details);
    const resolved = screen.getByRole("dialog", { name: "View details" });
    expect(within(resolved).getByText(notes)).toBeTruthy();
    expect(within(resolved).queryByRole("button", { name: /reject|approve/i })).toBeNull();
    if (index === 0) expect(within(resolved).getByText("68.50%")).toBeTruthy();
    fireEvent.click(within(resolved).getByRole("button", { name: "Close" }));
  }
});

it("paginates current evaluations without showing the previous program accordion", async () => {
  await open("/supervisor/evaluations", {
    roster: [
      { ...trainees[0], id: 8, name: "Former Intern", historical: true, training_program_id: 713 },
      ...Array.from({ length: 10 }, (_, index) => ({ ...trainees[0], id: 20 + index, name: `Current intern ${index}` })),
      { ...trainees[1], evaluation_eligibility: { allowed: false, reason: "The evaluation window has not opened yet." } },
    ],
  });
  const panel = screen.getByRole("tabpanel");
  fireEvent.click(await within(panel).findByRole("button", { name: "Next page" }));
  expect(within(panel).getByText("The evaluation window has not opened yet.")).toBeTruthy();
  expect(within(panel).queryByRole("button", { name: "Evaluate" })).toBeNull();
  expect(within(panel).queryByText("Previous Program Evaluations")).toBeNull();
  expect(within(panel).queryByText("Former Intern")).toBeNull();
});

it("shows historical expired and pending requests as read-only and excludes them from the pending count", async () => {
  await open("/supervisor/evaluations", {
    requests: [
      { ...request, actionable: false },
      { ...request, id: 11, status: "expired", actionable: false, historical: true, training_program_id: 805 },
      { ...request, id: 12, historical: true, training_program_id: 806 },
    ],
  });
  // Navigate after the mount effect has applied the response.
  fireEvent.click(await screen.findByRole("tab", { name: "Re-evaluation", exact: true }));
  const history = (await screen.findByText("Previous Program Re-evaluation Requests")).closest("details");
  expect(history.open).toBe(false);
  history.open = true;
  expect(within(history).getByText("805")).toBeTruthy();
  expect(within(history).getByText("Rejected automatically (deadline passed)")).toBeTruthy();
  expect(within(history).queryByRole("button", { name: "Review Request" })).toBeNull();
  const buttons = within(history).getAllByRole("button", { name: "View details", exact: true });
  expect(buttons).toHaveLength(2);
  for (const button of buttons) {
    expect(button.classList.contains(buttonStyles.secondary)).toBe(true);
    fireEvent.click(button);
    const review = screen.getByRole("dialog", { name: "View details" });
    expect(within(review).queryByRole("button", { name: /reject|approve/i })).toBeNull();
    fireEvent.click(within(review).getByRole("button", { name: "Close" }));
  }
});

it("shows only actionable requests in the mobile group and handles Escape from its children", async () => {
  vi.stubGlobal("matchMedia", () => ({ matches: true, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
  await open("/supervisor/evaluations?tab=reevaluation", {
    requests: [request, { ...request, id: 10, historical: true }, { ...request, id: 11, actionable: false }],
  });
  const trigger = document.querySelector('[aria-controls="staff-sidebar"]');
  fireEvent.click(trigger);
  const drawer = screen.getByRole("dialog");
  expect(drawer.querySelectorAll("nav button[aria-expanded]")).toHaveLength(2);
  const child = await within(drawer).findByRole("button", { name: /Re-evaluation 1/ });
  expect(child.getAttribute("aria-current")).toBe("page");
  child.focus();
  fireEvent.keyDown(child, { key: "Escape" });
  expect(document.activeElement).toBe(trigger);
  expect(trigger.getAttribute("aria-expanded")).toBe("false");
});

it.each([
  ["evaluations/2/evaluate", "evaluation"],
  ["evaluations/re-evaluations/9/evaluate", "reevaluation"],
])("marks the parent destination for the nested editor %s", async (path, tab) => {
  vi.stubGlobal("matchMedia", () => ({ matches: true, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
  await open(`/supervisor/${path}`);
  fireEvent.click(document.querySelector('[aria-controls="staff-sidebar"]'));
  const current = document.querySelector('#sidebar-evaluations a[aria-current="page"]');
  expect(current.getAttribute("href")).toBe(`/supervisor/evaluations?tab=${tab}`);
});
