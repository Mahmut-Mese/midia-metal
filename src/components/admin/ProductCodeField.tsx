import { useEffect, useState } from "react";
import { apiFetch } from "@/lib/api";

interface Props {
    name: string;
    productId?: number;
    value: string;
    onChange: (code: string) => void;
}

export default function ProductCodeField({ name, productId, value, onChange }: Props) {
    const title = name.trim();
    const [result, setResult] = useState<{ title: string; code: string; productId?: number }>();
    const current = result?.title === title && result.productId === productId ? result : undefined;

    useEffect(() => {
        if (!title || title.length > 255) return undefined;
        const request = new AbortController();
        const timer = window.setTimeout(async () => {
            const params = new URLSearchParams({ name: title });
            if (productId) params.set("product_id", String(productId));
            try {
                const { code } = await apiFetch<{ code: string }>("/admin/product-code-recommendation?" + params, { signal: request.signal });
                if (!request.signal.aborted) setResult({ title, productId, code });
            } catch {
                if (!request.signal.aborted) setResult({ title, productId, code: "" });
            }
        }, 300);
        return () => { clearTimeout(timer); request.abort(); };
    }, [title, productId]);

    return (
        <div className="col-span-2 sm:col-span-1 min-w-0">
            <label htmlFor="product-code" className="block text-sm font-medium text-gray-700">Product Code (SKU)</label>
            <input id="product-code" type="text" required maxLength={40} value={value} autoComplete="off" spellCheck={false}
                pattern="[A-Z0-9][A-Z0-9._\-]{0,39}" title="Start with a letter or number. Use letters, numbers, dots, underscores or hyphens."
                onChange={event => onChange(event.target.value.toUpperCase())}
                aria-describedby="product-code-hint" placeholder="e.g. SINK-2000-RH"
                className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm p-2 border" />
            <div id="product-code-hint" aria-live="polite" className="mt-1.5 flex flex-wrap items-baseline gap-x-2 gap-y-1 text-xs text-gray-600">
                {!title ? "Enter a name to see a recommended code." : title.length > 255 ? "Use a product name of up to 255 characters." : !current ? "Checking available codes…" : !current.code ?
                    "Suggestion unavailable. Enter a unique product code." : <>
                        <span>Recommended</span>
                        <span className="break-all font-mono font-medium text-gray-800">{current.code}</span>
                        {value !== current.code && <button type="button" onClick={() => onChange(current.code)}
                            className="font-semibold text-[#10275c] underline underline-offset-2">Use code</button>}
                    </>}
            </div>
        </div>
    );
}
