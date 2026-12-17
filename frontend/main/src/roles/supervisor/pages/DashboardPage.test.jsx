import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { MemoryRouter } from "react-router-dom";
import DashboardPage from "./DashboardPage";
import { getDashboardDataSupervisorApi } from "../../../Api/SupervisorApi/supervisorApi";

vi.mock("../../../Api/SupervisorApi/supervisorApi", () => ({ getDashboardDataSupervisorApi: vi.fn() }));
vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: (key) => key }) }));
afterEach(() => { cleanup(); vi.clearAllMocks(); });
const mount = () => render(<MemoryRouter><DashboardPage /></MemoryRouter>);

it("renders server counts and refreshes when the window regains focus", async () => {
  getDashboardDataSupervisorApi.mockResolvedValueOnce({ data: { tasks_count: 7, trainees_count: 3 } })
    .mockResolvedValueOnce({ data: { tasks_count: 8, trainees_count: 4 } });
  mount();
  expect(await screen.findByText("7")).toBeTruthy();
  expect(screen.getByText("3")).toBeTruthy();
  fireEvent.focus(window);
  expect(await screen.findByText("8")).toBeTruthy();
  expect(screen.getByText("4")).toBeTruthy();
});

it("shows a retryable error instead of invented zero counts", async () => {
  getDashboardDataSupervisorApi.mockRejectedValueOnce(new Error("offline"))
    .mockResolvedValueOnce({ data: { tasks_count: 2, trainees_count: 1 } });
  mount();
  expect(await screen.findByRole("alert")).toBeTruthy();
  expect(screen.queryByText("0")).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "dashboard.retry" }));
  expect(await screen.findByText("2")).toBeTruthy();
});

it("cancels the request when leaving the dashboard", async () => {
  getDashboardDataSupervisorApi.mockImplementation(() => new Promise(() => {}));
  const view = mount();
  await waitFor(() => expect(getDashboardDataSupervisorApi).toHaveBeenCalledTimes(1));
  const signal = getDashboardDataSupervisorApi.mock.calls[0][0];
  view.unmount();
  expect(signal.aborted).toBe(true);
});
