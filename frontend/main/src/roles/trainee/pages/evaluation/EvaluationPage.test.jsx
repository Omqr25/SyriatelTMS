import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, expect, it, vi } from "vitest";
import AppRouter from "../../../../routes/AppRouter";
import i18n from "../../../../i18n";
import { getTraineeEvaluation, requestReEvaluation } from "../../../../Api/Trainee/evaluationApi";

vi.mock("../../../../context/AuthContext", () => ({
  useAuth: () => ({ user: { sub: 1, roles: ["TRAINEE"] } }),
}));
vi.mock("../../../../context/NotificationContext", () => ({
  NotificationProvider: ({ children }) => children,
  useNotifications: () => ({ unreadCount: 0 }),
}));
vi.mock("../../../../Api/Trainee/evaluationApi", () => ({
  getTraineeEvaluation: vi.fn(),
  requestReEvaluation: vi.fn(),
}));

const evaluation = {
  profile: { trainee_name: "Test Intern", supervisor_name: "Test Supervisor", department: "Engineering" },
  evaluation_date: "01-12-2026 10:30",
  overall_rating: "4.50",
  score: "90.00",
  description: "Saved general notes",
  potential_for_hiring: true,
  indicators: [
    { id: 2, name: "Technical Knowledge Acquisition", name_ar: "اكتساب المعرفة التقنية", rating: 5, score: 100, notice: "Saved criterion note", weight: "2.3000" },
    { id: 1, name: "Practical Application of Skills", name_ar: "التطبيق العملي للمهارات", rating: 4, score: 80 },
  ],
};

afterEach(() => {
  cleanup();
  vi.resetAllMocks();
});

async function open(locale, result = evaluation, canRequest = true) {
  await i18n.changeLanguage(locale);
  getTraineeEvaluation.mockResolvedValue({
    data: { evaluation: result, can_request_reevaluation: canRequest },
  });
  return render(
    <MemoryRouter initialEntries={["/trainee/evaluation"]}>
      <AppRouter />
    </MemoryRouter>,
  );
}

it.each([
  ["en", "ltr", ["Criterion", "Rating", "Notes"], ["Technical Knowledge Acquisition", "Practical Application of Skills"]],
  ["ar", "rtl", ["المعيار", "الدرجة", "الملاحظات"], ["اكتساب المعرفة التقنية", "التطبيق العملي للمهارات"]],
])("renders the saved V1 result through the actual trainee route in %s", async (locale, dir, headings, names) => {
  await open(locale);
  const table = await screen.findByRole("table");
  expect(document.documentElement.dir).toBe(dir);
  expect(within(table).getAllByRole("columnheader").map((cell) => cell.textContent)).toEqual(["#", ...headings]);
  expect(within(table).getAllByRole("rowheader").map((cell) => cell.textContent)).toEqual(names);
  expect(within(table).getByText("5 / 5")).toBeTruthy();
  expect(within(table).getByText("4 / 5")).toBeTruthy();
  expect(within(table).getByText("Saved criterion note")).toBeTruthy();
  expect(screen.queryByRole("progressbar")).toBeNull();
  for (const text of ["Test Intern", "Test Supervisor", "Engineering", "01/12/2026 10:30", "4.50 / 5", "90.00%", "Saved general notes"]) {
    expect(screen.getByText(text)).toBeTruthy();
  }
  expect(screen.queryByText(/evaluation\.Technical|Potential for Hiring|إمكانية التوظيف|2\.3000/i)).toBeNull();
});

it("keeps the existing request dialog and hides the action after submission or reload", async () => {
  const page = await open("en");
  await screen.findByRole("table");
  const button = screen.getByRole("button", { name: "Re-Evaluate" });
  fireEvent.click(button);
  const dialog = screen.getByRole("dialog", { name: "Re-Evaluation Request" });
  fireEvent.change(within(dialog).getByRole("textbox", { name: "Reason" }), { target: { value: "Please review the rating." } });
  requestReEvaluation.mockResolvedValue({ message: "Request sent." });
  fireEvent.click(within(dialog).getByRole("button", { name: "Send" }));
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(requestReEvaluation).toHaveBeenCalledWith({ reason: "Please review the rating." });
  expect(screen.getByRole("status").textContent).toMatch(/Pending|already used/);
  expect(screen.queryByRole("button", { name: "Re-Evaluate" })).toBeNull();

  page.unmount();
  await open("en", evaluation, false);
  await screen.findByRole("table");
  expect(screen.getByRole("status").textContent).toMatch(/Pending|already used/);
  expect(screen.queryByRole("button", { name: "Re-Evaluate" })).toBeNull();
});

it("keeps legacy scores on their original scale", async () => {
  await open("en", {
    ...evaluation,
    overall_rating: null,
    indicators: [{ id: 1, name: "Legacy criterion", rating: null, score: 80 }],
  });
  const table = await screen.findByRole("table");
  expect(within(table).getByRole("rowheader", { name: "Legacy criterion" })).toBeTruthy();
  expect(within(table).getByText("80 / 100")).toBeTruthy();
  expect(screen.queryByText(/\s\/ 5$/)).toBeNull();
});
