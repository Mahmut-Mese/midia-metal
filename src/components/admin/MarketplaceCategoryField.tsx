import { useId, useMemo, useRef, useState } from "react";
import { ArrowLeft, ChevronRight, Search, X } from "lucide-react";
import { channelNames } from "@/lib/adminChannels";
import { amazonCategories, amazonSuggestionTerms } from "@/lib/amazonCategories";
import type { Suggestions } from "@/lib/channelDefaults";
import type { Marketplace } from "@/lib/channelPreparation";
import { categoryIndex, findCategories, type CategoryChoice, type CategoryTree } from "@/lib/ebayCategories";
import AdminDialog, { AdminDialogTitle } from "./AdminDialog";

export type CategoryFieldProps = {
    optional: boolean;
    productName: string;
    value: string;
    suggestion?: Suggestions[`${Marketplace}_category`];
    onChange: (id: string) => void;
};

type Source = {
    market: Marketplace;
    data?: CategoryTree;
    isRefetchError?: boolean;
    retry?: () => void;
};

const action = "font-medium text-indigo-700 underline underline-offset-2";
const row = "flex w-full items-center justify-between gap-2 px-4 py-3 text-left text-sm text-[#10275c] hover:bg-sky-50 focus-visible:bg-sky-50 focus-visible:outline-offset-[-2px]";
const input = "block w-full rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900";
const nodeId = /^[1-9]\d{0,14}$/;

export function AmazonCategoryField(props: CategoryFieldProps) {
    const [open, setOpen] = useState(false);
    return <MarketplaceCategoryField {...props} market="amazon" open={open} setOpen={setOpen} data={amazonCategories} />;
}

export default function MarketplaceCategoryField({ productName, value, optional, suggestion, onChange, open, setOpen, ...source }:
    CategoryFieldProps & Source & { open: boolean; setOpen: (open: boolean) => void }) {
    const id = useId();
    const label = channelNames[`${source.market}-uk`];
    const choices = useMemo(() => source.data ? categoryIndex(source.data) : [], [source.data]);
    const selected = choices.find(choice => choice.id === value);
    return <div className="min-w-0">
        <span id={id}>{label} category{optional && " (optional)"}</span>
        <button type="button" aria-haspopup="dialog" aria-labelledby={id + " " + id + "-selection"}
            className="mt-1 flex w-full items-center gap-2 rounded-md border border-gray-300 bg-white px-2 py-2 text-left text-sm hover:border-indigo-600"
            onClick={() => setOpen(true)}>
            <Search size={16} className="shrink-0 text-indigo-700" aria-hidden />
            <span id={id + "-selection"} className="min-w-0 flex-1 [overflow-wrap:anywhere]">
                {value ? <>
                    <strong className="whitespace-pre-wrap text-[#10275c]">{selected?.name ?? (source.market === "amazon" ? value : "Category " + value)}</strong>
                    {selected && <span className="block text-xs text-gray-600">{selected.path} · {value}</span>}
                </> : "Search or browse categories"}
            </span>
            {value && <span className="text-xs font-medium text-indigo-700">Change</span>}
        </button>
        {value && source.data && !selected && <p className="text-amber-800">{source.market === "amazon"
            ? nodeId.test(value) ? "Custom category ID. Check it in Seller Central before going live."
                : "This name is saved locally. Choose a UK category ID to include it in an Amazon sandbox submission."
            : "This category is missing from the UK list. Check it before publishing."}</p>}
        <div className="flex flex-wrap justify-between gap-x-2">
            {suggestion && (value === suggestion.value ? <span>From {suggestion.source}</span> :
                <button type="button" className={action + " min-w-0 text-left [overflow-wrap:anywhere]"} onClick={() => onChange(suggestion.value)}>
                    Use {suggestion.value} from {suggestion.source}
                </button>)}
            {value && <button type="button" className={action + " ml-auto"} onClick={() => onChange("")}>Clear category</button>}
        </div>
        {open && <AdminDialog onClose={() => setOpen(false)}>
            <div className="relative flex h-[min(85dvh,42rem)] w-full min-w-0 max-w-2xl flex-col overflow-y-auto rounded-lg bg-white text-sm text-gray-700 shadow-xl">
                <AdminDialogTitle className="p-4 pr-14 text-lg font-bold text-[#10275c]">Choose an {label} category</AdminDialogTitle>
                <CategoryBrowser {...source} label={label} value={value} productName={productName} choices={choices}
                    select={id => { onChange(id); setOpen(false); }} />
                <button type="button" className="absolute right-2 top-2 p-3" aria-label="Close category chooser" onClick={() => setOpen(false)}><X size={20} /></button>
            </div>
        </AdminDialog>}
    </div>;
}

type Branch = Extract<CategoryTree["categories"][number], { children: unknown }>;
function CategoryBrowser({ market, data, retry, isRefetchError, label, value, productName, choices, select }: Source & {
    label: string; value: string; productName: string; choices: CategoryChoice[]; select: (id: string) => void;
}) {
    const [query, setQuery] = useState("");
    const [limit, setLimit] = useState(40);
    const [parents, setParents] = useState<Branch[]>([]);
    const results = useRef<HTMLDivElement>(null);
    const search = query.trim();
    const terms = search || (market === "amazon" ? amazonSuggestionTerms(productName) : productName);
    const { matches, related } = useMemo(() => findCategories(choices, terms, !search), [choices, search, terms]);
    const parent = parents.at(-1);
    const path = parents.map(node => node.name).join(" › ");
    const nodes = parent?.children ?? data?.categories ?? [];
    function browse(next: Branch[]) {
        setParents(next);
        results.current?.focus();
        results.current?.scrollTo?.(0, 0);
    }
    function option(choice: Pick<CategoryChoice, "id" | "path" | "name">) {
        return <button type="button" className={row} key={choice.id} onClick={() => select(choice.id)}>
            <span className="min-w-0">
                <strong className="block">{choice.name}</strong>
                <span className="block text-xs leading-5 text-gray-600">{choice.path}</span>
            </span>
            <span className="max-w-[40%] shrink-0 text-right text-xs text-gray-500">{choice.id}</span>
        </button>;
    }
    if (!data && retry) {
        return <div className="space-y-3 overflow-y-auto px-4 pb-4">
            <p role="alert">The UK category list is unavailable. You can keep editing and choose a category later.</p>
            <button type="button" className={action} onClick={retry}>Try again</button>
            <label className="block">Category ID if known (optional)
                <input className={input} inputMode="numeric" value={query} maxLength={20}
                    onChange={event => setQuery(event.target.value)} />
            </label>
            <button type="button" disabled={!/^\d+$/.test(search)} className={action + " disabled:text-gray-500"} onClick={() => select(search)}>Use category ID</button>
        </div>;
    }
    return <>
        <div className="shrink-0 border-b px-4 pb-4">
            <input type="search" className={input} aria-label={`Search ${label} categories`} placeholder="Search by category name or ID"
                value={query} onChange={event => { setQuery(event.target.value); setLimit(40); results.current?.scrollTo?.(0, 0); }}
                onKeyDown={event => { if (event.key === "Enter") event.preventDefault(); }} />
            {(data?.stale || isRefetchError) && <p className="mt-2 text-xs text-amber-800">Using the last saved UK category list.</p>}
            {market === "amazon" && <>
                <p className="mt-2 text-xs leading-5 text-gray-600">
                    This shortlist covers Midia products. Check the category in Seller Central before going live.{" "}
                    <a href="https://sellermagnet-api.com/amazon-categories/uk" target="_blank" rel="noopener noreferrer"
                        className={action} aria-label="Find more UK IDs on SellerMagnet (opens in a new tab)">Find more UK IDs on SellerMagnet ↗</a>
                </p>
                <ManualCategory value={value} select={select} />
            </>}
        </div>
        <div className="min-h-32 overflow-y-auto overscroll-contain rounded-b-lg [overflow-wrap:anywhere]" ref={results} tabIndex={-1}>
            {!data ? <p role="status" className="p-4">Loading {label} categories…</p> : search ? <>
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
                </button> : <h3 className="bg-gray-50 px-4 py-2 font-semibold text-[#10275c]">
                    {market === "amazon" ? `Browse ${choices.length} UK categories` : "Browse all categories"}
                </h3>}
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

function ManualCategory({ value, select }: { value: string; select: (id: string) => void }) {
    const [custom, setCustom] = useState(value);
    const invalid = /^\d+$/.test(custom.trim()) && !nodeId.test(custom.trim());
    return <details className="mt-2 text-xs">
        <summary className={"cursor-pointer " + action}>Enter category manually</summary>
        <div className="mt-2 flex flex-wrap items-end gap-2">
            <label className="min-w-0 flex-1 basis-56">
                Amazon UK category name or ID
                <input type="text" maxLength={255} className={input + " mt-1"} value={custom}
                    onChange={event => setCustom(event.target.value)}
                    onKeyDown={event => { if (event.key === "Enter") event.preventDefault(); }} />
            </label>
            <button type="button" className="rounded-md bg-[#10275c] px-3 py-2 text-sm font-medium text-white disabled:opacity-50"
                disabled={!custom.trim() || custom.length > 255 || invalid} onClick={() => select(custom.trim())}>Use category</button>
        </div>
        {invalid ? <p role="alert" className="mt-1 text-red-700">Use a positive ID of up to 15 digits without leading zeros.</p>
            : <p className="mt-1 text-gray-600">Names stay in Midia. Only numeric IDs are sent to the sandbox.</p>}
    </details>;
}
