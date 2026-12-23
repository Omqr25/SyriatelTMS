import { ChevronDown, ChevronUp } from "lucide-react";
import { useTableSort } from "./useTableSort";
import styles from "./Table.module.css";

function cellClass(column, localClass) {
  return [
    column.align === "center" && styles.center,
    column.compact && styles.compact,
    localClass,
  ].filter(Boolean).join(" ");
}

export function TableHead({ columns, sort, onSort }) {
  return (
    <thead className={styles.header}>
      <tr>
        <th scope="col" className={styles.number}>#</th>
        {columns.map(c => {
          const key = c.sortKey ?? c.key;
          const direction = sort?.key === key ? sort.direction : null;
          const sortable = !["action", "actions", "detail", "details", "select"].includes(key);
          return (
            <th key={c.key} scope="col" className={cellClass(c, c.headerClassName)}
              aria-sort={direction ? (direction === "asc" ? "ascending" : "descending") : undefined}>
              {sortable ? (
                <button type="button" className={styles.sortHeader}
                  onClick={event => onSort(key, event.target.closest("[data-direction]")?.dataset.direction
                    ?? (direction === "asc" ? "desc" : "asc"))}>
                  {c.header}
                  <span className={styles.arrows} aria-hidden="true">
                    <ChevronUp size={15} data-direction="asc" />
                    <ChevronDown size={15} data-direction="desc" />
                  </span>
                </button>
              ) : c.header}
            </th>
          );
        })}
      </tr>
    </thead>
  );
}

export default function Table(props) {
  const local = useTableSort(props.rows, props.columns, props.onSort ? null : props.defaultSortKey ?? "created_at");
  const { rows, sort, onSort } = props.onSort ? props : local;
  const { columns, rowKey = "id", emptyText, scrollLabel, page = 1, pageSize = 10 } = props;
  const offset = (page - 1) * pageSize;
  return (
    <div className={`${styles.wrap} ${styles.sharedWrap}`} role={scrollLabel ? "region" : undefined}
      aria-label={scrollLabel} tabIndex={scrollLabel ? 0 : undefined}>
      <table className={styles.table}>
        <TableHead columns={columns} sort={sort} onSort={onSort} />
        <tbody className={styles.body}>
          {rows.map((row, index) => (
            <tr className={styles.dataRow} key={row[rowKey]}>
              <td className={styles.number}>{offset + index + 1}</td>
              {columns.map((c) => (
                <td key={c.key} className={cellClass(c, c.className)}>
                  {c.render ? c.render(row) : row[c.key]}
                </td>
              ))}
            </tr>
          ))}
          {rows.length === 0 && (
            <tr>
              <td colSpan={columns.length + 1} className={styles.empty}>
                {emptyText}
              </td>
            </tr>
          )}
        </tbody>
      </table>
    </div>
  );
}
