import { useTranslation } from "react-i18next";
import PageMeta from "@/components/common/PageMeta";

// The internal layout keeps the same assistant session mounted across routes.
export default function Assistant() {
  const { t } = useTranslation("common", { keyPrefix: "assistant" });
  return <PageMeta title={t("title")} description={t("intro")} />;
}
