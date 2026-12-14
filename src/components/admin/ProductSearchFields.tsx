import { buildSeoTitle, productSearchMetadata } from "@/lib/seo";

type ProductSearchFieldsProps = {
    product: { name: string; search_title?: string; meta_description?: string; description?: string };
    siteName: string;
    onChange: (field: "search_title" | "meta_description", value: string) => void;
};

const inputStyle = "mt-1 block w-full rounded-md border border-gray-300 bg-white p-2 text-sm focus:border-indigo-500 focus:ring-indigo-500";

export default function ProductSearchFields({ product, siteName, onChange }: ProductSearchFieldsProps) {
    const preview = productSearchMetadata(product, siteName);
    return (
        <fieldset className="col-span-2 space-y-3 rounded-md border border-gray-200 p-4">
            <legend className="px-1 text-sm font-semibold text-gray-900">Search appearance</legend>
            <div>
                <label htmlFor="product-search-title" className="text-sm font-medium text-gray-700">Search title</label>
                <input id="product-search-title" className={inputStyle} maxLength={255}
                    value={product.search_title || ""} placeholder={product.name}
                    onChange={event => onChange("search_title", event.target.value)} />
            </div>
            <div>
                <label htmlFor="product-meta-description" className="text-sm font-medium text-gray-700">Meta description</label>
                <textarea id="product-meta-description" className={inputStyle} rows={3} maxLength={500}
                    value={product.meta_description || ""} placeholder="Summarise this product in one or two sentences."
                    onChange={event => onChange("meta_description", event.target.value)} />
            </div>
            {product.name && (
                <div className="border-t border-gray-200 pt-3">
                    <p className="text-xs font-medium text-gray-600">Search preview</p>
                    <p className="mt-1 break-words text-base text-indigo-800">{buildSeoTitle(preview.title, siteName)}</p>
                    <p className="break-words text-sm text-gray-700">{preview.description}</p>
                </div>
            )}
        </fieldset>
    );
}

export function ProductPhotoAltField({ label, value, onChange }: {
    label: string; value?: string; onChange: (value: string) => void;
}) {
    return (
        <label className="mt-2 block text-sm font-medium text-gray-700">
            {label}
            <textarea className={inputStyle} rows={2} maxLength={500} value={value || ""}
                placeholder="Describe what is visible in this photo."
                onChange={event => onChange(event.target.value)} />
        </label>
    );
}
