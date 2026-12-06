import styles from "./ProgressBar.module.css";

export default function ProgressBar({ value = 0, height = 50, tone = "brand", label, locale }) {
  const progress = Math.min(100, Math.max(0, Number(value) || 0));
  return (
    <div className={styles.progress} data-tone={tone}>
      <div className={styles.track} style={{ blockSize: height }} role="progressbar"
        aria-label={label} aria-valuemin={0} aria-valuemax={100} aria-valuenow={progress}>
        <span className={styles.fill} style={{ inlineSize: `${progress}%` }} />
      </div>
      <bdi className={styles.value}>{new Intl.NumberFormat(locale, {
        style: "percent", maximumFractionDigits: 0,
      }).format(progress / 100)}</bdi>
    </div>
  );
}
