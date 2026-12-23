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
  expect(screen.getAllByRole("cell").length).toBe(20);
  fireEvent.click(screen.getByRole("button", { name: "2" }));
  expect(screen.getByText("Row 11")).toBeTruthy();
  rerender(list(rows.slice(0, 10)));
  expect(screen.getAllByRole("cell")[1].textContent).toBe("Row 1");
  expect(screen.queryByRole("button", { name: "2" })).toBeNull();
  rerender(list(rows));
  expect(screen.getByText("Row 1")).toBeTruthy();
});

it("sorts all pages by recency, then by a rendered number, and keeps missing values last", () => {
  const items = rows.map(({ code }) => ({
    id: code,
    created_at: `2026-03-${String(12 - code).padStart(2, "0")}`,
    result: { score: code === 1 ? null : String(code) },
  }));
  const columns = [
    { key: "score", header: "Score", sortValue: row => row.result.score, render: row => row.result.score ?? "—" },
    { key: "actions", header: "Actions", render: row => `Open ${row.id}` },
  ];
  render(<PaginatedTable rows={items} columns={columns} />);
  const first = () => Array.from(screen.getAllByRole("row")[1].cells, cell => cell.textContent);
  expect(first()).toEqual(["1", "—", "Open 1"]);
  expect(screen.queryByRole("button", { name: "Actions" })).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "2" }));
  expect(first()).toEqual(["11", "11", "Open 11"]);
  const header = screen.getByRole("columnheader", { name: "Score" });
  fireEvent.click(header.querySelector('[data-direction="desc"]'));
  expect(header.getAttribute("aria-sort")).toBe("descending");
  expect(first()).toEqual(["1", "11", "Open 11"]);
  fireEvent.click(header.querySelector('[data-direction="asc"]'));
  expect(first()).toEqual(["1", "2", "Open 2"]);
  fireEvent.click(screen.getByRole("button", { name: "Score" }));
  expect(first()).toEqual(["1", "11", "Open 11"]);
  fireEvent.click(screen.getByRole("button", { name: "2" }));
  expect(first()).toEqual(["11", "—", "Open 1"]);
  expect(items[0].id).toBe(1);
});
