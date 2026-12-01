import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, expect, it, vi } from "vitest";
import { getEvaluationFormApi, getMyTraineesApi, getReevaluationRequestsApi } from "../../../Api/SupervisorApi/supervisorApi";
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
  getReevaluationRequestsApi: vi.fn(),
}));

const saved = { overall_rating: "4.00", score: "80.00", potential_for_hiring: true, description: "Saved notes" };
const trainees = [
  { id: 1, name: "Saved Intern", email: "saved@example.test", supervisor: "Test Supervisor", department: "Engineering", evaluation: saved },
  { id: 2, name: "New Intern", email: "new@example.test", evaluation: null },
];
const request = { id: 9, trainee: trainees[0], reason: "Please review my evaluation.", status: "pending", created_at: "2026-12-01T10:00:00Z", evaluation: saved };

afterEach(() => {
  cleanup();
  vi.resetAllMocks();
});

async function open(path) {
  await i18n.changeLanguage("en");
  getMyTraineesApi.mockResolvedValue({ data: trainees });
  getReevaluationRequestsApi.mockResolvedValue({ data: [request] });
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
  fireEvent.click(within(panel).getByRole("button", { name: "View and Revaluation" }));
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
  expect(within(table).getAllByRole("columnheader")).toHaveLength(5);
  expect(within(table).queryByRole("button")).toBeNull();
  expect(within(table).queryByText(/80|4\.00|evaluat/i)).toBeNull();
  expect(getReevaluationRequestsApi).not.toHaveBeenCalled();
});
