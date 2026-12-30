import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { GiftIcon } from "@/icons";

export type NewYearProps = {
  campaign: {
    visible: boolean;
    read: boolean;
    open: () => void;
    close: () => void;
    markRead: () => void;
  };
};

export default function NewYearGiftButton({ campaign }: NewYearProps) {
  const { t } = useTranslation("common", { keyPrefix: "newYear2027" });
  const { read, visible, open } = campaign;
  const label = t(read ? "readAgain" : "open");
  const button = useRef<HTMLButtonElement>(null);
  const wasOpen = useRef(false);
  const [hint, setHint] = useState(false);

  useEffect(() => {
    const dismissed = wasOpen.current && !visible;
    wasOpen.current = visible;
    if (!dismissed || !button.current?.getClientRects().length) return;
    button.current.focus({ preventScroll: true });
    if (read) return;
    const frame = requestAnimationFrame(() => setHint(true));
    const hide = () => setHint(false);
    const timer = window.setTimeout(hide, 3900);
    document.addEventListener("pointerdown", hide);
    return () => {
      cancelAnimationFrame(frame);
      window.clearTimeout(timer);
      document.removeEventListener("pointerdown", hide);
    };
  }, [visible, read]);

  return (
    <div className="relative shrink-0">
      <button
        type="button"
        ref={button}
        className="newyear-trigger"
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
      {hint && !read && !visible && (
        <span className="newyear-hint" role="status">
          {t("hint")}
        </span>
      )}
    </div>
  );
}
