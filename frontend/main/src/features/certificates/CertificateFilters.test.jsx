import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, expect, it, vi } from "vitest";
import * as api from "../../Api/certificateApi";
import CertificateArchiveTab from "./CertificateArchiveTab";
import CertificateIssuanceTab from "./CertificateIssuanceTab";
import CertificateTemplatesTab from "./templates/CertificateTemplatesTab";

vi.mock("../../Api/certificateApi");
vi.mock("./templates/TemplateEditor", () => ({ default: () => null }));
vi.mock("react-i18next", () => ({
  useTranslation: () => ({ t: translate, i18n: { dir: () => "ltr", language: "en" } }),
}));
const translate = (key) => key;
const click = (name) => fireEvent.click(screen.getByRole("button", { name }));
const tick = (ms) => act(async () => vi.advanceTimersByTime(ms));

async function open(component, url = "/") {
  vi.useFakeTimers();
  await act(async () => render(<MemoryRouter initialEntries={[url]} future={{
    v7_startTransition: true, v7_relativeSplatPath: true,
  }}>{component}</MemoryRouter>));
}

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.resetAllMocks();
});

it("debounces template search and applies the archive filter immediately", async () => {
  api.listCertificateTemplates.mockResolvedValue({ data: [], last_page: 1 });
  await open(<CertificateTemplatesTab />);
  fireEvent.change(screen.getByRole("searchbox"), { target: { value: "Sample" } });
  await tick(299);
  expect(api.listCertificateTemplates).toHaveBeenCalledTimes(1);
  await tick(1);
  expect(api.listCertificateTemplates.mock.lastCall[0]).toMatchObject({ search: "Sample", archived: 0, page: 1 });

  click("searchFilter.filters");
  await act(async () => fireEvent.click(screen.getByRole("checkbox")));
  expect(api.listCertificateTemplates.mock.lastCall[0]).toMatchObject({ search: "Sample", archived: 1, page: 1 });
  await act(async () => click("searchFilter.removeFilter"));
  expect(api.listCertificateTemplates.mock.lastCall[0].archived).toBe(0);
});

it("keeps issuance selectors visible and applies status immediately without narrowing bulk issuance or stopping polling", async () => {
  api.getIssuanceOptions.mockResolvedValue({
    programs: [{ id: 7, name: "Program", end_date: "2026-01-01" }],
    versions: [{ id: 9, name: "Template", version: 1 }],
  });
  api.getIssuanceRoster.mockResolvedValue({
    ready_ids: [1, 2], counts: { ready: 2, queued: 1 }, batches: [],
    name_window: {}, roster: { data: [], last_page: 1 },
  });
  api.postIssuance.mockResolvedValue({ trainee_ids: [1, 2], blocked: [] });
  await open(<CertificateIssuanceTab />, "/?program=7");

  expect(screen.getAllByRole("combobox")).toHaveLength(2);
  expect(screen.getByRole("combobox", { name: "issuance.templateVersion" }).value).toBe("9");
  fireEvent.change(screen.getByRole("searchbox"), { target: { value: "Sample" } });
  click("searchFilter.filters");
  await act(async () => fireEvent.change(screen.getByRole("combobox", { name: "issuance.status" }), { target: { value: "failed" } }));
  expect(api.getIssuanceRoster.mock.lastCall.slice(0, 2)).toEqual(["7", { search: "Sample", status: "failed", page: 1 }]);
  await tick(3000);
  expect(api.getIssuanceRoster).toHaveBeenCalledTimes(3);
  click("issuance.all");
  await act(async () => fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "issuance.review" })));
  expect(api.postIssuance).toHaveBeenCalledWith("7", "plan", { template_version_id: 9, mode: "all" });
});

it("lets HR choose a template during issuance and submits the reviewed program and trainee", async () => {
  api.getIssuanceOptions.mockResolvedValue({
    programs: [{ id: 7, name: "Program", end_date: "2026-01-01" }],
    versions: [{ id: 9, name: "Standard", version: 1 }, { id: 10, name: "Advanced", version: 1 }],
  });
  api.getIssuanceRoster.mockResolvedValue({
    ready_ids: [1], counts: { ready: 1 }, batches: [], name_window: {},
    roster: { data: [{ id: 1, name: "Alice", status: "ready", certificate_name: "Alice" }], last_page: 1 },
  });
  api.postIssuance.mockResolvedValueOnce({ trainee_ids: [1], blocked: [] }).mockResolvedValueOnce({ total: 1 });
  await open(<CertificateIssuanceTab />, "/?training_program_id=7");
  await act(async () => click("issuance.statuses.ready 1"));
  expect(api.getIssuanceRoster.mock.lastCall.slice(0, 2)).toEqual(["7", { search: "", status: "ready", page: 1 }]);
  click("issuance.individual");
  const dialog = within(screen.getByRole("dialog"));
  expect(dialog.getByRole("combobox", { name: "issuance.templateVersion" }).value).toBe("");
  fireEvent.change(dialog.getByRole("combobox", { name: "issuance.templateVersion" }), { target: { value: "10" } });
  await act(async () => fireEvent.click(dialog.getByRole("button", { name: "issuance.review" })));
  expect(api.postIssuance).toHaveBeenNthCalledWith(1, "7", "plan", { template_version_id: 10, mode: "explicit", trainee_ids: [1] });
  await act(async () => fireEvent.click(dialog.getByRole("button", { name: "issuance.confirm" })));
  expect(api.postIssuance).toHaveBeenNthCalledWith(2, "7", "confirm", {
    template_version_id: 10, trainee_ids: [1], confirmed: true, request_key: expect.any(String),
  });
  expect(screen.queryByRole("dialog")).toBeNull();
});

it("keeps issuance clickable and explains missing prerequisites without submitting", async () => {
  api.getIssuanceOptions.mockResolvedValue({ programs: [], versions: [] });
  api.getIssuanceRoster.mockResolvedValue({
    ready_ids: [1], counts: { ready: 1, failed: 1 }, batches: [], name_window: {}, roster: { data: [], last_page: 1 },
  });
  await open(<CertificateIssuanceTab />, "/?program=7");
  expect(screen.getByText("issuance.noTemplate")).toBeTruthy();
  expect(screen.getByRole("link", { name: "issuance.manageTemplates" }).getAttribute("href")).toBe("/?tab=templates");
  click("issuance.all");
  const guidance = within(screen.getByRole("dialog", { name: "issuance.all" }));
  expect(guidance.getByText("issuance.noTemplate")).toBeTruthy();
  expect(guidance.getByRole("link", { name: "issuance.manageTemplates" })).toBeTruthy();
  fireEvent.keyDown(screen.getByRole("dialog"), { key: "Escape" });
  click("issuance.selected (0)");
  expect(within(screen.getByRole("dialog")).getByText("issuance.selectFirst")).toBeTruthy();
  expect(api.postIssuance).not.toHaveBeenCalled();
  expect(screen.getByRole("button", { name: "issuance.retryAll" }).disabled).toBe(false);
});

it("offers guidance before a program is selected", async () => {
  api.getIssuanceOptions.mockResolvedValue({ programs: [], versions: [] });
  await open(<CertificateIssuanceTab />);
  click("issuance.retryAll");
  expect(within(screen.getByRole("dialog")).getByText("issuance.chooseProgram")).toBeTruthy();
  expect(api.postIssuance).not.toHaveBeenCalled();
});

it("selects all archive certificates across pages and downloads only the selected scope", async () => {
  api.getArchiveCertificates.mockImplementation(async (_, { search }) => ({
    program: { name: "Program" }, total: 2, results: { last_page: 2, data: search ? [] : [{ id: 1, trainee_name: "Alice" }] },
  }));
  api.getCertificatePackages.mockResolvedValue([]);
  api.requestCertificatePackage.mockResolvedValue({ id: 3, status: "queued", format: "zip" });
  await open(<CertificateArchiveTab />, "/?archiveProgram=7");
  const selectedZip = screen.getByRole("button", { name: "archive.downloadSelected.zip" });
  expect(selectedZip.disabled).toBe(true);
  expect(screen.queryByRole("button", { name: "archive.downloadAll.zip" })).toBeNull();
  const header = screen.getByRole("checkbox", { name: "archive.selectAll" });
  expect(api.requestCertificatePackage).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole("checkbox", { name: "issuance.selectTrainee" }));
  expect(header.indeterminate).toBe(true);
  fireEvent.change(screen.getByRole("searchbox"), { target: { value: "Hidden" } });
  await tick(300);
  expect(screen.queryByText("Alice")).toBeNull();
  expect(screen.getByRole("button", { name: "archive.downloadSelected.zip" }).disabled).toBe(false);
  expect(screen.queryByRole("button", { name: "action.reset" })).toBeNull();
  await act(async () => click("2"));
  expect(api.getArchiveCertificates.mock.lastCall[1].page).toBe(2);
  fireEvent.change(screen.getByRole("searchbox"), { target: { value: "Cancelled draft" } });
  await act(async () => click("searchFilter.clearSearch"));
  await tick(300);
  expect(api.getArchiveCertificates.mock.calls.some(([, query]) => query.search === "Cancelled draft")).toBe(false);
  expect(api.getArchiveCertificates.mock.lastCall[1]).toEqual({ search: "", page: 1 });
  expect(screen.getByRole("checkbox", { name: "issuance.selectTrainee" }).checked).toBe(true);
  fireEvent.click(header);
  expect(header.checked).toBe(true);
  expect(header.indeterminate).toBe(false);
  fireEvent.click(header);
  expect(selectedZip.disabled).toBe(true);
  fireEvent.click(header);
  fireEvent.click(screen.getByRole("checkbox", { name: "issuance.selectTrainee" }));
  expect(header.indeterminate).toBe(true);
  await act(async () => click("archive.downloadSelected.zip"));
  expect(api.requestCertificatePackage).toHaveBeenCalledWith("7", expect.objectContaining({
    format: "zip", selection: "all", except_ids: [1],
  }));
});
