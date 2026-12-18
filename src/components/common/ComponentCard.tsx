interface ComponentCardProps {
  title: string;
  action?: React.ReactNode;
  children: React.ReactNode;
  className?: string; // Additional custom classes for styling
  desc?: React.ReactNode;
  compact?: boolean;
  fillHeight?: boolean;
}

const ComponentCard: React.FC<ComponentCardProps> = ({
  title,
  action,
  children,
  className = "",
  desc = "",
  compact = false,
  fillHeight = false,
}) => {
  const bodyLayout = fillHeight ? "flex min-h-0 flex-1 flex-col" : "";
  const heading = (
    <>
      <h3 className="text-base font-semibold text-gray-800 dark:text-white/90">
        {title}
      </h3>
      {desc && (
        <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">{desc}</p>
      )}
    </>
  );

  return (
    <div
      className={`rounded-2xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03] ${fillHeight ? "flex flex-col" : ""} ${className}`}
    >
      {/* Card Header */}
      <div
        className={`${compact ? "px-5 pt-4 pb-2" : "px-6 py-5"} ${fillHeight ? "shrink-0" : ""}`}
      >
        {action ? (
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div>{heading}</div>
            {action}
          </div>
        ) : (
          heading
        )}
      </div>

      {/* Card Body */}
      <div
        className={`${
          compact
            ? "px-5 pt-2 pb-5"
            : "border-t border-gray-100 p-4 sm:p-6 dark:border-gray-800"
        } ${bodyLayout}`}
      >
        <div className={`${compact ? "space-y-4" : "space-y-6"} ${bodyLayout}`}>
          {children}
        </div>
      </div>
    </div>
  );
};

export default ComponentCard;
