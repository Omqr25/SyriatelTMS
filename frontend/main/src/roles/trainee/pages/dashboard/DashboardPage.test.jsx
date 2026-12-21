import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { getDahshboard } from "../../../../Api/Trainee/dashboardApi";
import DashboardPage from "./DashboardPage";

vi.mock("../../../../Api/Trainee/dashboardApi", () => ({ getDahshboard: vi.fn() }));
vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: key => key }) }));
afterEach(cleanup);

it("uses the full open task count even when the preview shows only part of the list", async () => {
    getDahshboard.mockResolvedValue({
        data: {
            assigned_tasks_count: 7,
            completed_tasks_count: 1,
            open_tasks_count: 6,
            open_tasks: [{ id: 2, name: "Due next week" }],
            upcoming_deadline_tasks: [],
        },
    });
    render(<MemoryRouter><DashboardPage /></MemoryRouter>);

    expect(await screen.findByText("Due next week")).toBeTruthy();
    const header = screen.getByRole("heading", { name: "dashboard.openTasks" }).closest("header");
    expect(within(header).getByText("6")).toBeTruthy();
    expect(screen.queryByText("dashboard.viewAllTasks")).toBeNull();
    expect(screen.getByRole("link", { name: /Due next week/ }).getAttribute("href"))
        .toBe("/trainee/tasks/details/2");
});

it("links nonzero counters to the program and leaves empty counters static", async () => {
    getDahshboard.mockResolvedValue({
        data: {
            assigned_tasks_count: 1,
            completed_tasks_count: 0,
            open_tasks_count: 1,
            open_tasks: [{ id: 2, name: "One task" }],
        },
    });
    render(
        <MemoryRouter initialEntries={["/trainee/dashboard"]}>
            <Routes>
                <Route path="/trainee/dashboard" element={<DashboardPage />} />
                <Route path="/trainee/training-programs" element={<h1>Training program</h1>} />
            </Routes>
        </MemoryRouter>,
    );

    await screen.findByText("One task");
    expect(screen.getByText("dashboard.completed_tasks_count").closest("a")).toBeNull();
    fireEvent.click(screen.getByRole("link", { name: /dashboard.assigned_tasks_count/ }));
    expect(screen.getByRole("heading", { name: "Training program" })).toBeTruthy();
});

it("clears the previous plan's dashboard metrics at Damascus midnight in a gap", async () => {
    vi.useFakeTimers();
    try {
        vi.setSystemTime(new Date("2030-01-01T20:59:59Z"));
        getDahshboard.mockResolvedValueOnce({ data: {
            assigned_tasks_count: 7, completed_tasks_count: 6, open_tasks_count: 1,
            open_tasks: [{ id: 1, name: "Old assignment" }],
        } }).mockResolvedValueOnce({ data: {
            assigned_tasks_count: 0, completed_tasks_count: 0, open_tasks_count: 0, open_tasks: [],
        } });
        render(<MemoryRouter><DashboardPage /></MemoryRouter>);
        await act(() => vi.advanceTimersByTimeAsync(999));
        expect(screen.getByText("Old assignment")).toBeTruthy();
        await act(() => vi.advanceTimersByTimeAsync(1));
        expect(screen.queryByText("Old assignment")).toBeNull();
        expect(screen.getByText("dashboard.noOpenTasks")).toBeTruthy();
        expect(screen.getByText("dashboard.assigned_tasks_count").closest("a")).toBeNull();
        expect(screen.queryByText("7")).toBeNull();
    } finally {
        vi.useRealTimers();
    }
});
