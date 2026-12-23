import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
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
    data: [{ id: 1, status, name: status === "completed" ? "Former trainee" : "Current trainee" }],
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

it("pages through mixed statuses and resets to page one when searching or filtering", async () => {
  await i18n.changeLanguage("en");
  const statuses = ["active", "completed", "inactive", "fired"];
  const people = Array.from({ length: 12 }, (_, id) => ({
    id, status: statuses[id % statuses.length], name: `Trainee ${id}`,
  }));
  getAllTraineesApi.mockImplementation(async ({ status, page, search, limit }) => {
    const matches = people.filter(row => (status === "all" || row.status === status) && row.name.includes(search));
    return { data: matches.slice((page - 1) * limit, page * limit),
      meta: { total: matches.length, total_pages: Math.ceil(matches.length / limit) } };
  });
  render(<TraineesPage />);
  const status = screen.getByRole("combobox", { name: "Status" });
  expect(status.value).toBe("active");
  await screen.findByText("Trainee 0");
  fireEvent.change(status, { target: { value: "all" } });
  const active = await screen.findByRole("row", { name: /Trainee 4/ });
  expect(within(active).getByRole("button", { name: "Dismiss trainee" })).toBeTruthy();
  const fired = screen.getByRole("row", { name: /Trainee 3/ });
  expect(within(fired).getByText("Fired")).toBeTruthy();
  expect(within(fired).queryByRole("button", { name: "Dismiss trainee" })).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "Next page" }));
  await screen.findByText("Trainee 11");
  fireEvent.change(screen.getByRole("searchbox"), { target: { value: "Trainee 10" } });
  expect(getAllTraineesApi).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2, search: "", status: "all" }));
  await waitFor(() => expect(getAllTraineesApi).toHaveBeenLastCalledWith(
    expect.objectContaining({ page: 1, search: "Trainee 10", status: "all" }),
  ));
  fireEvent.change(status, { target: { value: "inactive" } });
  const inactive = await screen.findByRole("row", { name: /Trainee 10/ });
  expect(within(inactive).getByText("Inactive")).toBeTruthy();
  expect(screen.queryByRole("button", { name: "Dismiss trainee" })).toBeNull();
  expect(getAllTraineesApi).toHaveBeenLastCalledWith(expect.objectContaining({
    page: 1, search: "Trainee 10", status: "inactive",
  }));
});

it("numbers a server page and applies sorting to the filtered list from page one", async () => {
  await i18n.changeLanguage("en");
  getAllTraineesApi.mockImplementation(async ({ page }) => ({
    data: [{ id: 100 + page, name: `Page ${page}`, status: "active" }],
    meta: { total: 11, total_pages: 2 },
  }));
  render(<TraineesPage />);
  fireEvent.click(await screen.findByRole("button", { name: "Next page" }));
  const row = await screen.findByRole("row", { name: /Page 2/ });
  expect(row.cells[0].textContent).toBe("11");
  fireEvent.click(screen.getByRole("columnheader", { name: "Name" }).querySelector('[data-direction="desc"]'));
  await screen.findByText("Page 1");
  expect(getAllTraineesApi).toHaveBeenLastCalledWith({
    page: 1, limit: 10, search: "", status: "active", sort: "name", direction: "desc",
  });
  fireEvent.click(screen.getByRole("button", { name: "Next page" }));
  await screen.findByText("Page 2");
  expect(getAllTraineesApi).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2, sort: "name", direction: "desc" }));
});
