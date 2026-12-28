import { useTranslation } from "react-i18next";
import { GiftReplayIcon } from "@/icons";

interface NewYearLetterProps {
  index: number;
  name: string;
  close: () => void;
  replay: () => void;
}

export default function NewYearLetter({
  index,
  name,
  close,
  replay,
}: NewYearLetterProps) {
  const { t } = useTranslation("common", { keyPrefix: "newYear2027" });
  const signature = t("signature");
  return (
    <article className="letter">
      <span aria-hidden="true" className="sparks" />
      <span className="crest" aria-hidden="true" />
      <h2 id="newyear-heading">{t(`letters.${index}.title`)}</h2>
      <div className="rule">{t("date")}</div>
      <div className="message">
        <p className="recipient">{t(`letters.${index}.recipient`, { name })}</p>
        <p>{t(`letters.${index}.body`)}</p>
        <p>{t(`letters.${index}.wish`)}</p>
      </div>
      <strong className="signature">
        <span>{signature[0]}</span>{signature.slice(1)}
      </strong>
      <div className="letter-actions">
        <button type="button" className="replay" onClick={replay}>
          <GiftReplayIcon className="size-4 rtl:rotate-180" aria-hidden="true" />
          {t("replay")}
        </button>
        <button type="button" className="done" onClick={close}>
          {t("close")}
        </button>
      </div>
    </article>
  );
}
