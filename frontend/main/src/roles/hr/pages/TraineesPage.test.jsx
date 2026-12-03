import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { getAllTraineesApi } from "../../../Api/HrApi/traineesApi";
import i18n from "../../../i18n";
import TraineesPage from "./TraineesPage";

vi.mock("../../../Api/HrApi/traineesApi", () => ({
  getAllTraineesApi: vi.fn(),
  fireTraineeApi: vi.fn(),
}));

afterEach(cleanup);

it("lets HR review completed trainees and reserves dismissal for active trainees", async () => {
  await i18n.changeLanguage("en");
  getAllTraineesApi.mockImplementation(async ({ status }) => ({
    data: [{ id: 1, name: status === "completed" ? "Former trainee" : "Current trainee" }],
    meta: { total: 1, total_pages: 1 },
  }));
  render(<TraineesPage />);

  await screen.findByText("Current trainee");
  expect(screen.getByRole("button", { name: "Dismiss trainee" })).toBeTruthy();
  fireEvent.change(screen.getByRole("combobox", { name: "Status" }), { target: { value: "completed" } });

  const former = await screen.findByRole("row", { name: /Former trainee/ });
  expect(within(former).getByText("Completed")).toBeTruthy();
  expect(screen.queryByRole("button", { name: "Dismiss trainee" })).toBeNull();
  expect(getAllTraineesApi).toHaveBeenLastCalledWith({ page: 1, limit: 10, search: "", status: "completed" });
});
