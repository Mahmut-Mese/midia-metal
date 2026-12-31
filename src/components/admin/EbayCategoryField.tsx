import { useId, useMemo, useRef, useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { ArrowLeft, ChevronRight, Search, X } from "lucide-react";
import { apiFetch } from "@/lib/api";
import type { Suggestions } from "@/lib/channelDefaults";
import { categoryIndex, findCategories, type CategoryChoice, type CategoryTree, type EbayCategory } from "@/lib/ebayCategories";
import AdminDialog, { AdminDialogTitle } from "./AdminDialog";

type Props = {
    enabled: boolean;
    optional: boolean;
    productName: string;
    value: string;
    suggestion?: Suggestions["ebay_category"];
    onChange: (id: string) => void;
};

const action = "font-medium text-indigo-700 underline underline-offset-2";
const row = "flex w-full items-center justify-between gap-2 px-4 py-3 text-left text-sm text-[#10275c] hover:bg-sky-50 focus-visible:bg-sky-50 focus-visible:outline-offset-[-2px]";
const input = "block w-full rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900";

function useCategories(enabled: boolean) {
    return useQuery({
        queryKey: ["ebay-uk", "category-tree"],
        queryFn: ({ signal }) => apiFetch<CategoryTree>("/admin/sales-channels/ebay-uk/categories", { signal }),
        staleTime: 15 * 60 * 1000, enabled, retry: false,
    });
}

export default function EbayCategoryField({ enabled, productName, value, optional, suggestion, onChange }: Props) {
    const [open, setOpen] = useState(false);
    const id = useId();
    const tree = useCategories(enabled || open);
    const choices = useMemo(() => tree.data ? categoryIndex(tree.data) : [], [tree.data]);
    const selected = choices.find(choice => choice.id === value);
    return <div>
        <span id={id}>eBay UK category{optional && " (optional)"}</span>
        <button type="button" aria-haspopup="dialog" aria-labelledby={id + " " + id + "-selection"}
            className="mt-1 flex w-full items-center gap-2 rounded-md border border-gray-300 bg-white px-2 py-2 text-left text-sm hover:border-indigo-600"
            onClick={() => setOpen(true)}>
            <Search size={16} className="shrink-0 text-indigo-700" aria-hidden />
            <span id={id + "-selection"} className="min-w-0 flex-1 [overflow-wrap:anywhere]">
                {value ? <>
                    <strong className="text-[#10275c]">{selected?.name ?? "Category " + value}</strong>
                    {selected && <span className="block text-xs text-gray-600">{selected.path} · {value}</span>}
                </> : "Search or browse categories"}
            </span>
            {value && <span className="text-xs font-medium text-indigo-700">Change</span>}
        </button>
        {value && tree.data && !selected && <p className="text-amber-800">This category is missing from the UK list. Check it before publishing.</p>}
        <div className="flex flex-wrap justify-between gap-x-2">
            {suggestion && (value === suggestion.value ? <span>From {suggestion.source}</span> :
                <button type="button" className={action} onClick={() => onChange(suggestion.value)}>
                    Use {suggestion.value} from {suggestion.source}
                </button>)}
            {value && <button type="button" className={action + " ml-auto"} onClick={() => onChange("")}>Clear category</button>}
        </div>
        {open && <AdminDialog onClose={() => setOpen(false)}>
            <div className="relative flex h-[min(85dvh,42rem)] w-full max-w-2xl flex-col rounded-lg bg-white text-sm text-gray-700 shadow-xl">
                <AdminDialogTitle className="p-4 pr-14 text-lg font-bold text-[#10275c]">Choose an eBay UK category</AdminDialogTitle>
                <CategoryBrowser tree={tree} productName={productName} choices={choices} select={id => { onChange(id); setOpen(false); }} />
                <button type="button" className="absolute right-2 top-2 p-3" aria-label="Close category chooser" onClick={() => setOpen(false)}><X size={20} /></button>
            </div>
        </AdminDialog>}
    </div>;
}

type Branch = Extract<EbayCategory, { children: EbayCategory[] }>;
function CategoryBrowser({ tree, productName, choices, select }: {
    tree: ReturnType<typeof useCategories>; productName: string; choices: CategoryChoice[]; select: (id: string) => void;
}) {
    const [query, setQuery] = useState("");
    const [limit, setLimit] = useState(40);
    const [parents, setParents] = useState<Branch[]>([]);
    const results = useRef<HTMLDivElement>(null);
    const search = query.trim();
    const { matches, related } = useMemo(() => findCategories(choices, search || productName, !search), [choices, search, productName]);
    const parent = parents.at(-1);
    const path = parents.map(node => node.name).join(" › ");
    const nodes = parent?.children ?? tree.data?.categories ?? [];
    function browse(next: Branch[]) {
        setParents(next);
        results.current?.focus();
        results.current?.scrollTo?.(0, 0);
    }
    function option(choice: Pick<CategoryChoice, "id" | "path" | "name">) {
        return <button type="button" className={row} key={choice.id} onClick={() => select(choice.id)}>
            <span>
                <strong className="block">{choice.name}</strong>
                <span className="block text-xs leading-5 text-gray-600">{choice.path}</span>
            </span>
            <span className="shrink-0 text-xs text-gray-500">{choice.id}</span>
        </button>;
    }
    if (!tree.data && tree.isError) {
        return <div className="space-y-3 overflow-y-auto px-4 pb-4">
            <p role="alert">The UK category list is unavailable. You can keep editing and choose a category later.</p>
            <button type="button" className={action} onClick={() => tree.refetch()}>Try again</button>
            <label className="block">Category ID if known (optional)
                <input className={input} inputMode="numeric" value={query} maxLength={20}
                    onChange={event => setQuery(event.target.value)} />
            </label>
            <button type="button" disabled={!/^\d+$/.test(search)} className={action + " disabled:text-gray-500"} onClick={() => select(search)}>Use category ID</button>
        </div>;
    }
    return <>
        <div className="border-b px-4 pb-4">
            <input type="search" className={input} aria-label="Search eBay UK categories" placeholder="Search by category name or ID"
                value={query} onChange={event => { setQuery(event.target.value); setLimit(40); results.current?.scrollTo?.(0, 0); }}
                onKeyDown={event => { if (event.key === "Enter") event.preventDefault(); }} />
            {(tree.data?.stale || tree.isRefetchError) && <p className="mt-2 text-xs text-amber-800">Using the last saved UK category list.</p>}
        </div>
        <div className="min-h-0 overflow-y-auto overscroll-contain rounded-b-lg [overflow-wrap:anywhere]" ref={results} tabIndex={-1}>
            {!tree.data ? <p role="status" className="p-4">Loading eBay UK categories…</p> : search ? <>
                <p role="status" className="bg-gray-50 px-4 py-2 text-xs font-medium">
                    {!matches.length ? "No matches. Try a shorter term or clear the search to browse." :
                        (related ? "Related categories" : "Matching categories") + " · " + matches.length}
                    {matches.length > limit && " · Showing the first " + limit}
                </p>
                <div className="divide-y">{matches.slice(0, limit).map(option)}</div>
                {matches.length > limit && <button type="button" className={row + " underline"} onClick={() => setLimit(limit + 40)}>Show more results</button>}
            </> : <>
                {!parent && matches.length > 0 && <>
                    <h3 className="bg-sky-50 px-4 py-2 font-semibold text-[#10275c]">Suggested for {productName}</h3>
                    <div className="divide-y">{matches.slice(0, 4).map(option)}</div>
                </>}
                {parent ? <button type="button" className={row + " bg-gray-50 font-medium"} onClick={() => browse(parents.slice(0, -1))}>
                    <ArrowLeft aria-hidden size={16} className="shrink-0" /><span className="flex-1">Back · {path}</span>
                </button> : <h3 className="bg-gray-50 px-4 py-2 font-semibold text-[#10275c]">Browse all categories</h3>}
                <div className="divide-y">
                    {[...nodes].sort((a, b) => a.name.localeCompare(b.name, "en-GB")).map(node =>
                        "children" in node ? <button type="button" key={node.name} className={row} onClick={() => browse([...parents, node])}>
                            {node.name}<ChevronRight size={16} aria-hidden />
                        </button> : option({ ...node, path }))}
                </div>
            </>}
        </div>
    </>;
}
