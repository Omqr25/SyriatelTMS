import Badge from "../../../components/ui/Badge";

export function employabilityOptions(t) {
  return [
    ["yes", t("evaluation:yes")],
    ["no", t("evaluation:no")],
    ["unspecified", t("applicants.notSpecified")],
  ];
}

export function employabilityColumn(t) {
  return {
    key: "potential_for_hiring",
    header: t("evaluation:employability"),
    compact: true,
    render: ({ potential_for_hiring: value }) => value == null ? "—" : (
      <Badge tone={value ? "green" : "red"}>{t(value ? "evaluation:yes" : "evaluation:no")}</Badge>
    ),
  };
}
