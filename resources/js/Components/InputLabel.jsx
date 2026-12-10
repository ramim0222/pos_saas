import { t } from "@/lib/i18n";

export default function InputLabel({
    value,
    className = '',
    children,
    ...props
}) {
    return (
        <label
            {...props}
            className={
                `block text-sm font-medium text-gray-700 ` +
                className
            }
        >
            {value ? (typeof value === "string" ? t(value) : value) : children}
        </label>
    );
}
