import { useState } from "react";
import Pagination from "./Pagination";
import Table from "./Table";

const PAGE_SIZE = 10;

// Only for complete lists. Keep selectors and actions on the full parent dataset.
export default function PaginatedTable({ rows, targetId, rowKey = "id", ...props }) {
  const totalPages = Math.ceil(rows.length / PAGE_SIZE);
  const [page, setPage] = useState(1);
  const [previousTarget, setPreviousTarget] = useState(null);
  const index = targetId ? rows.findIndex(row => String(row[rowKey]) === String(targetId)) : -1;
  const target = index < 0 ? null : targetId;

  // Resolve deep links before the parent's focus effect, then allow manual navigation.
  if (target !== previousTarget) {
    setPreviousTarget(target);
    if (target != null) setPage(Math.floor(index / PAGE_SIZE) + 1);
  } else if (page > Math.max(1, totalPages)) {
    setPage(Math.max(1, totalPages));
  }

  const start = (page - 1) * PAGE_SIZE;
  return <>
    <Table {...props} rowKey={rowKey} rows={rows.slice(start, start + PAGE_SIZE)} />
    {totalPages > 1 && <Pagination currentPage={page} totalPages={totalPages} onPageChange={setPage} />}
  </>;
}
