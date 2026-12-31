import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { apiFetch } from "@/lib/api";
import type { CategoryTree } from "@/lib/ebayCategories";
import MarketplaceCategoryField, { type CategoryFieldProps } from "./MarketplaceCategoryField";

export default function EbayCategoryField({ enabled, ...props }: CategoryFieldProps & { enabled: boolean }) {
    const [open, setOpen] = useState(false);
    const tree = useQuery({
        queryKey: ["ebay-uk", "category-tree"],
        queryFn: ({ signal }) => apiFetch<CategoryTree>("/admin/sales-channels/ebay-uk/categories", { signal }),
        staleTime: 15 * 60 * 1000, enabled: enabled || open, retry: false,
    });
    return <MarketplaceCategoryField {...props} market="ebay" open={open} setOpen={setOpen}
        data={tree.data} isRefetchError={tree.isRefetchError} retry={tree.isError ? () => tree.refetch() : undefined} />;
}
