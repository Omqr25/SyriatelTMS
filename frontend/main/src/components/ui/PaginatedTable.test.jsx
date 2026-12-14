import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, expect, it } from "vitest";
import "../../i18n";
import PaginatedTable from "./PaginatedTable";

afterEach(cleanup);
const rows = Array.from({ length: 11 }, (_, i) => ({ code: i + 1, name: `Row ${i + 1}` }));
const list = (items, targetId) => <PaginatedTable rows={items} targetId={targetId}
  columns={[{ key: "name", header: "Name" }]} rowKey="code" emptyText="Empty" />;

it("resolves late deep links, allows navigation and preserves the page when the link is consumed", () => {
  const { rerender } = render(list([], "11"));
  expect(screen.getByText("Empty")).toBeTruthy();
  rerender(list(rows, "11"));
  expect(screen.getByText("Row 11")).toBeTruthy();
  fireEvent.click(screen.getByRole("button", { name: "1" }));
  expect(screen.queryByText("Row 11")).toBeNull();
  rerender(list(rows, "1"));
  rerender(list(rows, "11"));
  rerender(list(rows));
  expect(screen.getByText("Row 11")).toBeTruthy();
});

it("clamps after removal and keeps the input order", () => {
  const { rerender } = render(list(rows));
  expect(screen.getAllByRole("cell").length).toBe(10);
  fireEvent.click(screen.getByRole("button", { name: "2" }));
  expect(screen.getByText("Row 11")).toBeTruthy();
  rerender(list(rows.slice(0, 10)));
  expect(screen.getAllByRole("cell")[0].textContent).toBe("Row 1");
  expect(screen.queryByRole("button")).toBeNull();
  rerender(list(rows));
  expect(screen.getByText("Row 1")).toBeTruthy();
});
