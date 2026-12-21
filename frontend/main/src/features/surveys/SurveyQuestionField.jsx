import Button from "../../components/ui/Button";
import { useId } from "react";
import { useTranslation } from "react-i18next";
import { Input, Textarea } from "../../components/ui/Field";
import Card from "../../components/ui/Card";
import styles from "./TraineeSurveys.module.css";

const CHOICE_TYPES = new Set(["single_choice", "multiple_choice"]);
const RATING_LENGTHS = { rating_5: 5, rating_10: 10 };

function QuestionChoices({ choices, selected, multiple, name, onChange }) {
  return choices.map(({ id, label }) => (
    <label key={id} className={styles.choice}>
      <input
        type={multiple ? "checkbox" : "radio"}
        name={name}
        value={id}
        checked={selected.includes(id)}
        onChange={(event) => onChange(id, event.target.checked)}
      />
      <bdi>{label}</bdi>
    </label>
  ));
}

export default function SurveyQuestionField({ question, index, value, onChange, error, disabled }) {
  const { t, i18n } = useTranslation("traineeSurvey");
  const id = useId();
  const hasBounds = question.type === "number" && (question.min_value != null || question.max_value != null);
  const ratingLength = question.type === "number" ? RATING_LENGTHS[question.ui_variant] : undefined;
  const isChoice = CHOICE_TYPES.has(question.type);
  const multiple = question.type === "multiple_choice";
  const score = value == null || value === "" ? null : Number(value);
  const minRating = Math.max(1, Math.ceil(question.min_value ?? 1));
  const maxRating = Math.min(ratingLength, Math.floor(question.max_value ?? ratingLength));
  const useRating = ratingLength && maxRating >= minRating
    && (score === null || (Number.isInteger(score) && score >= minRating && score <= maxRating));
  const formatNumber = new Intl.NumberFormat(i18n.language);
  const ratings = useRating
    ? Array.from({ length: maxRating - minRating + 1 }, (_, offset) => {
      const option = minRating + offset;
      return { id: option, label: formatNumber.format(option) };
    })
    : [];
  const selected = isChoice ? value ?? [] : score === null ? [] : [score];
  const choiceOptions = isChoice ? question.options : ratings;
  const scalarNumber = question.type === "number" && !useRating;
  const helpId = `${id}-help`;
  const errorId = `${id}-error`;

  function changeChoice(option, checked) {
    if (ratingLength) return onChange(String(option));
    if (!multiple) return onChange([option]);
    onChange(checked ? [...selected, option] : selected.filter((entry) => entry !== option));
  }

  return (
    <Card padded={false} className={styles.questionCard}>
      <fieldset
        className={styles.question}
        disabled={disabled}
        aria-describedby={[helpId, error ? errorId : ""].filter(Boolean).join(" ")}
        aria-invalid={error ? true : undefined}
      >
        <legend className={styles.prompt} id={`${id}-prompt`}>
          <span className={styles.promptLine}>
            <span className={styles.questionNumber}>{formatNumber.format(index + 1)}</span>
            <span className={styles.promptText}>
              <bdi>{question.prompt}</bdi>
              {question.required && <span className={styles.required}> {t("required")}</span>}
            </span>
          </span>
        </legend>
        <div id={helpId} className={styles.helper}>
          {question.helper_text && <p><bdi>{question.helper_text}</bdi></p>}
          {hasBounds && (
            <p>
              {question.min_value != null && t("min", { value: question.min_value })}
              {question.min_value != null && question.max_value != null && " · "}
              {question.max_value != null && t("max", { value: question.max_value })}
            </p>
          )}
        </div>
        {question.type === "text" && (
          <Textarea
            aria-labelledby={`${id}-prompt`}
            aria-required={question.required}
            dir="auto"
            value={value ?? ""}
            maxLength={question.max_length ?? 500}
            onChange={(event) => onChange(event.target.value)}
          />
        )}
        {scalarNumber && (
          <Input
            aria-labelledby={`${id}-prompt`}
            aria-required={question.required}
            type="text"
            inputMode="decimal"
            dir="ltr"
            value={value ?? ""}
            onChange={(event) => onChange(event.target.value)}
          />
        )}
        {(isChoice || ratings.length > 0) && (
          <>
            <div className={ratings.length > 0 ? styles.ratings : styles.choices}>
              <QuestionChoices choices={choiceOptions} selected={selected} multiple={multiple} name={id} onChange={changeChoice} />
            </div>
            {!disabled && !multiple && selected.length > 0 && (
              <Button size="sm" variant="ghost" className={styles.clear} onClick={() => onChange(isChoice ? [] : "")}>
                {t("clearAnswer")}
              </Button>
            )}
          </>
        )}
        {error && <p id={errorId} className={styles.error} role="alert">{error}</p>}
      </fieldset>
    </Card>
  );
}
