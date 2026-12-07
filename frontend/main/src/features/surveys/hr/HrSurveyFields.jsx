import { ArrowDown, ArrowUp, Plus, Trash2 } from "lucide-react";
import Button from "../../../components/ui/Button";
import { Field, Input, Select, Textarea } from "../../../components/ui/Field";
import { isChoice, moveItem, surveyQuestionTypes } from "./surveyFields";
import styles from "./HrSurveys.module.css";

export function SurveyCheckbox({ label, onChange, ...props }) {
  return (
    <label className={styles.checkbox}>
      <input type="checkbox" {...props} onChange={onChange && ((event) => onChange(event.target.checked))} />
      {label}
    </label>
  );
}

export function CohortField({ programs, title, placeholder, ...props }) {
  return (
    <Field label={title}>
      <Select className={styles.cohortSelect} {...props}>
        <option value="">{placeholder}</option>
        {programs.map(({ id, name }) => <option key={id} value={id}>{name}</option>)}
      </Select>
    </Field>
  );
}

function ReorderButtons({ t, item, index, count, onMove }) {
  return (
    <>
      <Button size="sm" variant="secondary" icon={ArrowUp} aria-label={t(`move.${item}Up`, { number: index + 1 })}
        disabled={index === 0} onClick={() => onMove(-1)} />
      <Button size="sm" variant="secondary" icon={ArrowDown} aria-label={t(`move.${item}Down`, { number: index + 1 })}
        disabled={index === count - 1} onClick={() => onMove(1)} />
    </>
  );
}

function NumericFields({ question, update, t }) {
  function chooseVariant(ui_variant) {
    const rating = { rating_5: "5", rating_10: "10" }[ui_variant];
    update(rating ? { ui_variant, min_value: "1", max_value: rating } : { ui_variant });
  }

  return (
    <div className={styles.fields}>
      <Field label={t("numericStyle")}>
        <Select value={question.ui_variant ?? ""} onChange={(event) => chooseVariant(event.target.value)}>
          <option value="">{t("numericInput")}</option>
          <option value="rating_5">{t("rating5")}</option>
          <option value="rating_10">{t("rating10")}</option>
        </Select>
      </Field>
      {["min_value", "max_value"].map((key) => (
        <Field key={key} label={t(key)}>
          <Input dir="ltr" inputMode="decimal" pattern={/[+\-]?(?:[0-9]{1,8}(?:\.[0-9]{1,4})?|\.[0-9]{1,4})/.source}
            value={question[key] ?? ""} readOnly={Boolean(question.ui_variant?.startsWith("rating_"))}
            onChange={(event) => update({ [key]: event.target.value })} />
        </Field>
      ))}
    </div>
  );
}

function ChoiceFields({ options, update, nextKey, t }) {
  return (
    <div className={styles.stack}>
      {options.map((option, index) => (
        <div className={styles.option} key={option.key}>
          <Field label={t("option", { number: index + 1 })}>
            <Input dir="auto" required value={option.label} maxLength={255}
              onChange={(event) => update(options.map((other) =>
                other.key === option.key ? { ...other, label: event.target.value } : other))} />
          </Field>
          <div className={styles.actions}>
            <ReorderButtons t={t} item="option" index={index} count={options.length}
              onMove={(offset) => update(moveItem(options, index, offset))} />
            <Button size="sm" variant="secondary" icon={Trash2} aria-label={t("removeOption")}
              onClick={() => update(options.filter(({ key }) => key !== option.key))} />
          </div>
        </div>
      ))}
      <div><Button size="sm" variant="secondary" icon={Plus}
        onClick={() => update([...options, { key: nextKey(), label: "" }])}>{t("addOption")}</Button></div>
    </div>
  );
}

export function SurveyQuestionFields({ questions, update, nextKey, t }) {
  return (
    <div className={styles.stack}>
      {questions.map((question, index) => {
        const updateQuestion = (change) => update(questions.map((item) =>
          item.key === question.key ? { ...item, ...change } : item));
        return (
          <fieldset key={question.key} className={styles.question}>
            <legend>{t("question", { number: index + 1 })}</legend>
            <div className={styles.questionTop}>
              <Field label={t("type")}>
                <Select value={question.type} onChange={(event) => updateQuestion({ type: event.target.value })}>
                  {surveyQuestionTypes.map((type) => <option key={type} value={type}>{t(`typeLabels.${type}`)}</option>)}
                </Select>
              </Field>
              <SurveyCheckbox label={t("required")} checked={question.required}
                onChange={(required) => updateQuestion({ required })} />
              <div className={styles.actions}>
                <ReorderButtons t={t} item="question" index={index} count={questions.length}
                  onMove={(offset) => update(moveItem(questions, index, offset))} />
                <Button size="sm" variant="secondary" icon={Trash2} aria-label={t("removeQuestion")}
                  onClick={() => update(questions.filter(({ key }) => key !== question.key))} />
              </div>
            </div>
            <Field label={t("prompt")}>
              <Input dir="auto" required value={question.prompt} maxLength={255}
                onChange={(event) => updateQuestion({ prompt: event.target.value })} />
            </Field>
            <Field label={t("helperText")}>
              <Textarea dir="auto" value={question.helper_text ?? ""} maxLength={2000}
                onChange={(event) => updateQuestion({ helper_text: event.target.value })} />
            </Field>
            {question.type === "text" && (
              <Field label={t("maxLength")}>
                <Input type="number" min="1" max="2000" step="1" value={question.max_length ?? 2000}
                  onChange={(event) => updateQuestion({ max_length: event.target.value })} />
              </Field>
            )}
            {question.type === "number" && <NumericFields question={question} update={updateQuestion} t={t} />}
            {isChoice(question.type) && <ChoiceFields options={question.options} nextKey={nextKey} t={t}
              update={(options) => updateQuestion({ options })} />}
          </fieldset>
        );
      })}
      <div>
        <Button variant="secondary" icon={Plus} onClick={() => update([
          ...questions, { key: nextKey(), type: "text", prompt: "", required: false, options: [] },
        ])}>{t("addQuestion")}</Button>
      </div>
    </div>
  );
}
