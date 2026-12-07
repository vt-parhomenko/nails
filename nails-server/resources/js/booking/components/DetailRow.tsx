/** Рядок картки запису: підпис ліворуч, значення праворуч («Готово», сторінка керування записом). */
export function DetailRow({ label, value }: { label: string; value: string }) {
    return (
        <div class="flex justify-between gap-3">
            <dt class="text-muted">{label}</dt>
            <dd class="text-right font-bold">{value}</dd>
        </div>
    );
}
