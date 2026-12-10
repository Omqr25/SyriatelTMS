import styles from './Table.module.css';

function cellClass(column, localClass) {
  return [
    column.align === 'center' && styles.center,
    column.compact && styles.compact,
    localClass,
  ].filter(Boolean).join(' ');
}

/**
 * Columns support align: 'start' | 'center', and compact no-wrap cells.
 * Custom renderers keep control of cell contents.
 */
export default function Table({ columns, rows, rowKey = 'id', emptyText, scrollLabel }) {
  return (
    <div className={`${styles.wrap} ${styles.sharedWrap}`} role={scrollLabel ? 'region' : undefined}
      aria-label={scrollLabel} tabIndex={scrollLabel ? 0 : undefined}>
      <table className={styles.table}>
        <thead className={styles.header}>
          <tr>
            {columns.map((c) => (
              <th key={c.key} scope="col" className={cellClass(c, c.headerClassName)} aria-sort={c.ariaSort}>{c.header}</th>
            ))}
          </tr>
        </thead>
        <tbody className={styles.body}>
          {rows.map((row) => (
            <tr className={styles.dataRow} key={row[rowKey]}>
              {columns.map((c) => (
                <td key={c.key} className={cellClass(c, c.className)}>
                  {c.render ? c.render(row) : row[c.key]}
                </td>
              ))}
            </tr>
          ))}
          {rows.length === 0 && (
            <tr>
              <td colSpan={columns.length} className={styles.empty}>
                {emptyText}
              </td>
            </tr>
          )}
        </tbody>
      </table>
    </div>
  );
}
