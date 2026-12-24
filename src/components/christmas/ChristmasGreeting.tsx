import { useEffect, useLayoutEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { CloseIcon, GiftIcon } from "@/icons";
import { useAuth } from "@/hooks/useAuth";
import type { ChristmasProps } from "./ChristmasGiftButton";
import ChristmasLetter from "./ChristmasLetter";

export default function ChristmasGreeting({ campaign }: ChristmasProps) {
  const { currentUser } = useAuth();
  const { t } = useTranslation("common", { keyPrefix: "christmas" });
  const { close, markRead, read } = campaign;
  const [screen, setScreen] = useState<"cover" | "opening" | "letter">(
    read ? "letter" : "cover",
  );
  const dialog = useRef<HTMLDialogElement>(null);
  const panel = useRef<HTMLDivElement>(null);
  const openButton = useRef<HTMLButtonElement>(null);
  const closeButton = useRef<HTMLButtonElement>(null);
  const name =
    currentUser?.name.trim().split(/\s+/).slice(-2).join(" ") ||
    t("fallbackName");
  const letter = screen === "letter";

  // The browser's top layer keeps the app header, chat bubble and forms inert.
  useLayoutEffect(() => {
    const element = dialog.current!;
    element.showModal();
    return () => element.close();
  }, []);

  useLayoutEffect(() => {
    if (panel.current) panel.current.scrollTop = 0;
    (letter ? closeButton : openButton).current?.focus({ preventScroll: true });
  }, [letter]);

  useEffect(() => {
    if (screen !== "opening") return;
    const timer = window.setTimeout(() => {
      markRead();
      setScreen("letter");
    }, 745);
    return () => window.clearTimeout(timer);
  }, [screen, markRead]);

  function reveal() {
    if (screen !== "cover") return;
    if (window.matchMedia("(prefers-reduced-motion: reduce)").matches) {
      markRead();
      setScreen("letter");
    } else {
      setScreen("opening");
    }
  }

  return (
    <dialog
      ref={dialog}
      className="christmas-dialog"
      aria-labelledby="christmas-heading"
      data-screen={screen}
      onCancel={(event) => {
        event.preventDefault();
        close();
      }}
      onClick={(event) => {
        if (event.target === event.currentTarget) close();
      }}
    >
      {!letter && <span aria-hidden="true" className="snow" />}
      <div ref={panel} className="panel">
        {letter ? (
          <ChristmasLetter
            name={name}
            replay={() => setScreen("cover")}
            close={close}
          />
        ) : (
          <section className="cover">
            <button
              type="button"
              className="photo"
              onClick={reveal}
              tabIndex={-1}
              aria-label={t("unwrap")}
            >
              <span className="glow" />
              <span className="lid" />
              <span className="rays" />
              <span className="burst" />
              <span className="brand" />
              <span className="stars" />
            </button>
            <div className="intro">
              <div className="occasion">
                <i />
                {t("occasion")}
                <i />
              </div>
              <h2 id="christmas-heading">{t("title")}</h2>
              <p>
                {t("dedication")} <strong>{name}</strong>
              </p>
              <button
                ref={openButton}
                className="open-gift"
                type="button"
                onClick={reveal}
              >
                <GiftIcon className="size-5" aria-hidden="true" />
                {t("open")}
              </button>
              <button className="later" type="button" onClick={close}>
                {t("later")}
              </button>
            </div>
            <span className="dust" aria-hidden="true" />
            <span className="flash" aria-hidden="true" />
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
