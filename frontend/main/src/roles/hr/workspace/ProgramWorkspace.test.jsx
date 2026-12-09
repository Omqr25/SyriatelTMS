import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter, useLocation, useNavigate } from "react-router-dom";
import { getProgramsApi } from "../../../Api/HrApi/registrationApi";
import i18n from "../../../i18n";
import { ProgramWorkspace, useProgramWorkspace } from "./ProgramWorkspace";

vi.mock("../../../Api/HrApi/registrationApi");

const longName = "Enterprise Software Engineering and Service Reliability ".repeat(4).trim();
const rows = [
  { id: 1, name: longName, phase: "upcoming" },
  { id: 2, name: "شبكات الاتصالات", phase: "registration_open" },
  { id: 3, name: "Operations", phase: "registration_closed" },
  { id: 4, name: "Support", phase: "in_progress" },
  { id: 5, name: "Completed intake", phase: "completed" },
  { id: 6, name: "Old cohort", phase: "in_progress", administratively_archived_at: "2025-03-01" },
  { id: 7, name: "Draft cohort", phase: "archived", is_draft: true, archived_at: "2025-03-01" },
].map((row) => ({ start_date: "2025-01-01", end_date: "2025-02-01", ...row }));
const preference = "syriatel-tms:hr-program";

function Current() {
  return <p>Data for {useProgramWorkspace()?.id}</p>;
}

function Navigation() {
  const { search } = useLocation();
  const navigate = useNavigate();
  return <><output aria-label="URL">{search}</output>
    <button onClick={() => navigate(-1)}>Back</button>
    <button onClick={() => navigate(1)}>Forward</button>
  </>;
}

function mount({ search = "?tab=overview&training_program_id=4", allowsCompleted = false } = {}) {
  return render(<MemoryRouter initialEntries={[`/hr/dashboard${search}`]}>
    <ProgramWorkspace title="Program Overview" allowsCompleted={allowsCompleted}
      history={(program) => <p>History for {program.id}</p>}>
      <Current />
    </ProgramWorkspace>
    <Navigation />
  </MemoryRouter>);
}

const trigger = () => screen.getByRole("button", { name: /Training program|البرنامج التدريبي/ });
const open = () => {
  fireEvent.click(trigger());
  return screen.getByRole("combobox");
};

beforeEach(async () => {
  await i18n.changeLanguage("en");
  getProgramsApi.mockResolvedValue({ programs: rows });
});
afterEach(() => {
  cleanup();
  sessionStorage.clear();
  vi.restoreAllMocks();
});

it("places the selector below the title and outside the program card", async () => {
  mount({ search: "?training_program_id=1" });
  await screen.findByText("Data for 1");
  const heading = screen.getByRole("heading", { name: "Program Overview" });
  const button = trigger();
  const card = screen.getByText(longName, { selector: "strong bdi" }).closest("section");
  expect(heading.nextElementSibling.contains(button)).toBe(true);
  expect(button.closest("section")).toBeNull();
  expect(button.parentElement.nextElementSibling).toBe(card);
  expect(button.querySelector("bdi").title).toBe(longName);
  expect(button.textContent).not.toContain("2025");
});

it("groups the original eligible options, shows lifecycle and dates, and filters without switching scope", async () => {
  mount();
  await screen.findByText("Data for 4");
  const input = open();
  expect(document.activeElement).toBe(input);
  const current = within(screen.getByRole("group", { name: "Current & Upcoming Programs" }));
  const history = within(screen.getByRole("group", { name: "Historical Programs" }));
  for (const phase of ["Upcoming", "Registration open", "Registration closed", "Training in progress", "Draft"]) {
    expect(current.getByText(phase, { exact: true })).toBeTruthy();
  }
  expect(history.getByText("Completed", { exact: true })).toBeTruthy();
  expect(history.getByText("Archived", { exact: true })).toBeTruthy();
  expect(current.getByRole("option", { name: /Support/ }).getAttribute("aria-selected")).toBe("true");
  expect(current.getByRole("option", { name: /Enterprise Software Engineering/ }).textContent).toMatch(/Jan 1, 2025.*Feb 1, 2025/);
  fireEvent.change(input, { target: { value: "OPERATIONS" } });
  expect(screen.getAllByRole("option")).toHaveLength(1);
  expect(screen.getByRole("option", { name: /Operations/ })).toBeTruthy();
  fireEvent.change(input, { target: { value: "شبكات" } });
  expect(screen.getByRole("option", { name: /شبكات الاتصالات/ })).toBeTruthy();
  fireEvent.change(input, { target: { value: "no match" } });
  expect(screen.getByText("No programs match your search.")).toBeTruthy();
  fireEvent.keyDown(input, { key: "Enter" });
  expect(screen.getByText("Data for 4")).toBeTruthy();
  fireEvent.keyDown(input, { key: "Escape" });
  expect(screen.queryByRole("listbox")).toBeNull();
  expect(document.activeElement).toBe(trigger());
  open();
  fireEvent.pointerDown(screen.getByRole("heading", { name: "Program Overview" }));
  expect(screen.queryByRole("listbox")).toBeNull();
});

it("supports keyboard selection and keeps URL, history and stored selection in sync", async () => {
  const page = mount({ search: "?tab=overview&training_program_id=4&page=5&records=applicants" });
  await screen.findByText("Data for 4");
  fireEvent.keyDown(trigger(), { key: "ArrowDown" });
  const input = screen.getByRole("combobox");
  fireEvent.change(input, { target: { value: "intake" } });
  fireEvent.keyDown(input, { key: "ArrowDown" });
  fireEvent.keyDown(input, { key: "ArrowUp" });
  fireEvent.keyDown(input, { key: "Enter" });
  expect(await screen.findByText("History for 5")).toBeTruthy();
  expect(screen.getByLabelText("URL").textContent).toBe("?tab=overview&training_program_id=5");
  expect(sessionStorage.getItem(preference)).toBe("5");
  fireEvent.click(screen.getByRole("button", { name: "Back" }));
  expect(await screen.findByText("Data for 4")).toBeTruthy();
  fireEvent.click(screen.getByRole("button", { name: "Forward" }));
  expect(await screen.findByText("History for 5")).toBeTruthy();
  page.unmount();
  mount({ search: "?tab=overview" });
  expect(await screen.findByText("History for 5")).toBeTruthy();
  await waitFor(() => expect(screen.getByLabelText("URL").textContent).toContain("training_program_id=5"));
});

it("honors the unsaved-changes guard and shows historical programs with the existing completed override", async () => {
  mount({ allowsCompleted: true });
  await screen.findByText("Data for 4");
  const modal = document.createElement("div");
  modal.setAttribute("aria-modal", "true");
  document.body.append(modal);
  try {
    const confirm = vi.spyOn(window, "confirm").mockReturnValue(true).mockReturnValueOnce(false);
    open();
    fireEvent.click(screen.getByRole("option", { name: /Completed intake/ }));
    expect(confirm).toHaveBeenCalledOnce();
    expect(screen.getByText("Data for 4")).toBeTruthy();
    open();
    fireEvent.click(screen.getByRole("option", { name: /Completed intake/ }));
    expect(await screen.findByText("History for 5")).toBeTruthy();
    expect(screen.queryByText("Historical · read-only")).toBeNull();
    open();
    fireEvent.click(screen.getByRole("option", { name: /Old cohort/ }));
    expect(await screen.findByText("History for 6")).toBeTruthy();
    expect(screen.getByText("Historical · read-only")).toBeTruthy();
  } finally { modal.remove(); }
});

it("renders Arabic controls and groups with the page's RTL direction", async () => {
  await i18n.changeLanguage("ar");
  mount();
  await screen.findByText("Data for 4");
  expect(document.documentElement.dir).toBe("rtl");
  open();
  expect(screen.getByRole("combobox", { name: "ابحث عن برنامج" })).toBeTruthy();
  expect(screen.getByRole("group", { name: "البرامج التاريخية" })).toBeTruthy();
});
