import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { getAllTraineesApi } from "../../../Api/HrApi/traineesApi";
import SupervisorsPage from "./SupervisorsPage";

vi.mock("../../../Api/HrApi/traineesApi", () => ({ getAllTraineesApi: vi.fn() }));
vi.mock("../../../hooks/HrHooks/useDepartments", () => ({ default: () => ({ Departments: [] }) }));
vi.mock("../../../hooks/HrHooks/useSupervisors", () => ({
  default: () => ({
    supervisors: [
      { id: 7, name: "Sam", department: { name: "IT" } },
      { id: 8, name: "Dana", department: { name: "IT" } },
    ],
  }),
}));
vi.mock("react-i18next", () => ({
  useTranslation: () => ({
    t: (key, options) => options?.name ? key + " " + options.name : key,
    i18n: { dir: () => "ltr", language: "en" },
  }),
}));

afterEach(cleanup);

it("loads only the selected supervisor's active trainees and resets pagination on switch", async () => {
  getAllTraineesApi
    .mockResolvedValueOnce({ data: [{ id: 11, name: "Alex" }], meta: { total_pages: 2 } })
    .mockResolvedValueOnce({ data: [{ id: 12, name: "Jo" }], meta: { total_pages: 2 } })
    .mockResolvedValueOnce({ data: [], meta: { total_pages: 1 } });

  render(<SupervisorsPage />);
  expect(getAllTraineesApi).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole("button", { name: "supervisors.currentTrainees Sam" }));
  await screen.findByText("Alex");
  fireEvent.click(screen.getByRole("button", { name: "2" }));
  await screen.findByText("Jo");
  expect(getAllTraineesApi).toHaveBeenLastCalledWith({ trainer_id: 7, status: "active", page: 2, limit: 10 });

  fireEvent.keyDown(document, { key: "Escape" });
  fireEvent.click(screen.getByRole("button", { name: "supervisors.currentTrainees Dana" }));
  await screen.findByText("supervisors.noCurrentTrainees");
  expect(screen.queryByText("Jo")).toBeNull();
  expect(getAllTraineesApi).toHaveBeenLastCalledWith({ trainer_id: 8, status: "active", page: 1, limit: 10 });
});
