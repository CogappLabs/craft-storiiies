import type { ReactNode } from "react";

type Props = {
  label: ReactNode;
  thumbUrl?: string | null;
  removeLabel?: string;
  onRemove?: () => void;
};

/** Craft's small element chip markup, so the CP stylesheet styles it like a relation field. */
export default function Chip({
  label,
  thumbUrl,
  removeLabel,
  onRemove,
}: Props) {
  return (
    <div
      className={`chip small element${thumbUrl ? " hasthumb" : ""}${onRemove ? " removable" : ""}`}
    >
      {thumbUrl && (
        <div className="thumb">
          <img src={thumbUrl} alt="" />
        </div>
      )}
      <div className="chip-content">
        <div className="label">
          <span className="title">{label}</span>
        </div>
        {onRemove && (
          <div className="chip-actions">
            <button
              type="button"
              className="delete icon"
              title={removeLabel}
              aria-label={removeLabel}
              onClick={onRemove}
            />
          </div>
        )}
      </div>
    </div>
  );
}
