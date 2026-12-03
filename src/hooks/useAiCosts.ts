import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { getAiCosts } from "@/services/aiCostService";
import { ApiServiceError } from "@/services/apiClient";
import type { AiCostData, AiCostFilters } from "@/types/aiCosts";

export function aiCostToday() {
  return new Intl.DateTimeFormat("en-CA", {
    timeZone: "Asia/Ho_Chi_Minh",
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  }).format(new Date());
}
export function initialAiCostFilters(): AiCostFilters {
  const today = aiCostToday();
  return {
    start_date: `${today.slice(0, 7)}-01`,
    end_date: today,
    feature: "",
    model: "",
    page: 1,
  };
}

export function useAiCosts() {
  const [filters, setFilters] = useState(initialAiCostFilters);
  const [revision, setRevision] = useState(0);
  const [data, setData] = useState<AiCostData | null>(null);
  const [options, setOptions] = useState<AiCostData["options"]>({
    features: [],
    models: [],
  });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<"forbidden" | "invalid" | "load" | null>(
    null,
  );
  useEffect(() => {
    const controller = new AbortController();
    getAiCosts(filters, controller.signal)
      .then((result) => {
        if (!controller.signal.aborted) {
          setData(result);
          setOptions(result.options);
        }
      })
      .catch((reason: unknown) => {
        if (controller.signal.aborted) return;
        setError(
          reason instanceof ApiServiceError && reason.status === 403
            ? "forbidden"
            : reason instanceof ApiServiceError && reason.status === 422
              ? "invalid"
              : "load",
        );
      })
      .finally(() => {
        if (!controller.signal.aborted) setLoading(false);
      });
    return () => controller.abort();
  }, [filters, revision]);

  function load(next: AiCostFilters = filters) {
    setLoading(true);
    setError(null);
    setData(null);
    setFilters(next);
    setRevision((value) => value + 1);
  }
  return { filters, data, options, loading, error, load };
}

export function useAiCostFeatureLabel() {
  const { t } = useTranslation("common", { keyPrefix: "aiCosts" });
  return (feature: string) =>
    t(`featureNames.${feature}`, { defaultValue: feature });
}
