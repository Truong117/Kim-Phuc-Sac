import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { GiftIcon } from "@/icons";
import type { useChristmasCampaign } from "@/hooks/useChristmasCampaign";

export type ChristmasProps = {
  campaign: ReturnType<typeof useChristmasCampaign>;
};

export default function ChristmasGiftButton({ campaign }: ChristmasProps) {
  const { t } = useTranslation("common", { keyPrefix: "christmas" });
  const { visible, open, read } = campaign;
  const button = useRef<HTMLButtonElement>(null);
  const wasVisible = useRef(false);
  const [hint, setHint] = useState(false);
  const label = t(read ? "readAgain" : "openGift");

  useEffect(() => {
    const justDismissed = wasVisible.current && !visible;
    wasVisible.current = visible;
    if (!justDismissed || !button.current?.getClientRects().length) return;
    button.current.focus({ preventScroll: true });
    if (read) return;
    const frame = requestAnimationFrame(() => setHint(true));
    const hide = () => setHint(false);
    const timer = window.setTimeout(hide, 3900);
    document.addEventListener("pointerdown", hide);
    window.addEventListener("resize", hide);
    return () => {
      cancelAnimationFrame(frame);
      window.clearTimeout(timer);
      document.removeEventListener("pointerdown", hide);
      window.removeEventListener("resize", hide);
    };
  }, [read, visible]);

  return (
    <div className="relative shrink-0">
      <button
        type="button"
        ref={button}
        className="christmas-trigger"
        data-unread={!read}
        aria-haspopup="dialog"
        aria-expanded={visible}
        aria-label={label}
        title={label}
        onClick={() => {
          setHint(false);
          open();
        }}
      >
        <GiftIcon className="size-6" aria-hidden="true" />
      </button>
      {hint && !visible && !read && (
        <span className="christmas-hint" role="status">
          {t("hint")}
        </span>
      )}
    </div>
  );
}
