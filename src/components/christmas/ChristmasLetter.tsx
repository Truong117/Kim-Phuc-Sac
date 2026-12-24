import { useTranslation } from "react-i18next";
import { ChristmasHeartIcon, GiftReplayIcon } from "@/icons";

type LetterProps = {
  name: string;
  replay: () => void;
  close: () => void;
};

export default function ChristmasLetter({ name, replay, close }: LetterProps) {
  const { t } = useTranslation("common", { keyPrefix: "christmas" });
  return (
    <article className="letter">
      <span className="mark" aria-hidden="true" />
      <h2 id="christmas-heading" lang="en">
        {t("greeting")}
      </h2>
      <div className="year">
        <span />
        2026
        <span />
      </div>
      <div className="message">
        <p className="recipient">{t("recipient", { name })}</p>
        <p>{t("intro")}</p>
        <p>{t("story")}</p>
        <p>
          <strong>{t("thanks")}</strong> {t("together")}
        </p>
        <p>{t("wish", { name })}</p>
      </div>
      <div className="signature">
        <span>{t("regards")}</span>
        <strong>{t("signature")}</strong>
        <ChristmasHeartIcon aria-hidden="true" />
      </div>
      <div className="letter-actions">
        <button
          className="replay"
          type="button"
          aria-label={t("replayLabel")}
          onClick={replay}
        >
          <GiftReplayIcon aria-hidden="true" className="size-4" />
          {t("replay")}
        </button>
        <button className="done" type="button" onClick={close}>
          {t("done")}
        </button>
      </div>
    </article>
  );
}
