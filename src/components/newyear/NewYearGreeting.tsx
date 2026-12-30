import { useLayoutEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { useAuth } from "@/hooks/useAuth";
import { CloseIcon } from "@/icons";
import type { NewYearProps } from "./NewYearGiftButton";
import NewYearLetter from "./NewYearLetter";

export default function NewYearGreeting({
  campaign,
  index,
}: NewYearProps & { index: number }) {
  const { currentUser } = useAuth();
  const { t } = useTranslation("common", { keyPrefix: "newYear2027" });
  const { close, markRead, read } = campaign;
  const [letter, setLetter] = useState(read);
  const dialog = useRef<HTMLDialogElement>(null);
  const panel = useRef<HTMLDivElement>(null);
  const openButton = useRef<HTMLButtonElement>(null);
  const closeButton = useRef<HTMLButtonElement>(null);
  const name =
    currentUser?.name.trim().split(/\s+/).slice(-2).join(" ") ||
    t("fallbackName");

  // Native top layer keeps the card above the header and chat without
  // changing the page's z-index, scroll position or focus handlers.
  useLayoutEffect(() => {
    const element = dialog.current!;
    if (!element.showModal) {
      close();
      return;
    }
    element.showModal();
    return () => element.close();
  }, [close]);

  useLayoutEffect(() => {
    if (panel.current) panel.current.scrollTop = 0;
    (letter ? closeButton : openButton).current?.focus({ preventScroll: true });
  }, [letter]);

  return (
    <dialog
      className="newyear-dialog"
      ref={dialog}
      aria-labelledby="newyear-heading"
      data-screen={letter ? "letter" : "cover"}
      onCancel={(event) => {
        event.preventDefault();
        close();
      }}
      onClick={(event) => {
        if (event.target === event.currentTarget) close();
      }}
    >
      <div className="panel" ref={panel}>
        {letter ? (
          <NewYearLetter
            index={index}
            name={name}
            replay={() => setLetter(false)}
            close={close}
          />
        ) : (
          <section className="cover">
            <div className="scene" aria-hidden="true">
              <span className="crest" />
            </div>
            <div className="intro">
              <h2 id="newyear-heading">{t("title")}</h2>
              <div className="rule" aria-hidden="true">✦</div>
              <p>{t("dedication", { name })}</p>
              <button
                type="button"
                ref={openButton}
                className="open-gift"
                onClick={() => {
                  markRead();
                  setLetter(true);
                }}
              >
                <span aria-hidden="true" className="envelope" />
                {t("open")}
              </button>
              <button type="button" className="later" onClick={close}>
                {t("later")}
              </button>
            </div>
          </section>
        )}
        <button
          type="button"
          ref={closeButton}
          className="dismiss"
          aria-label={t("close")}
          onClick={close}
        >
          <CloseIcon className="size-5" aria-hidden="true" />
        </button>
      </div>
    </dialog>
  );
}
