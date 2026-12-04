/** Placeholders while the deferred `entries` prop loads. */
export function CardsSkeleton() {
    return (
        <div className="wn-cards" aria-hidden="true">
            <div className="dr-skeleton wn-skeleton wn-skeleton--hero" />
            <div className="dr-skeleton wn-skeleton wn-skeleton--card" />
            <div className="dr-skeleton wn-skeleton wn-skeleton--card" />
        </div>
    );
}

export function RowsSkeleton() {
    return (
        <div className="wn-rows" aria-hidden="true">
            {[0, 1, 2].map((i) => (
                <div key={i} className="dr-skeleton wn-skeleton wn-skeleton--row" />
            ))}
        </div>
    );
}
