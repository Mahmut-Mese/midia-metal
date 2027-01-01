import { useRef, useState } from "react";
import { ChevronDown, Layers, Pencil, Plus, X } from "lucide-react";
import type { Attribute, AttributeEdit } from "@/lib/variantCombinations";

type Props = {
    attributes: Attribute[];
    rowCount: number;
    onSave: (edit: AttributeEdit) => void;
    onEditing: (editing: boolean) => void;
};

const secondary = "inline-flex items-center justify-center gap-2 rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-[#10275c] hover:bg-slate-50";
const field = "block min-w-0 w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-normal text-slate-900 focus:border-blue-600";
const split = (text: string) => text.split(/[,\n]/).map(value => value.trim()).filter(Boolean).map(value => ({ value }));

export default function CombinationBuilder({ rowCount, attributes, onSave, onEditing }: Props) {
    const [edit, setEdit] = useState<AttributeEdit | null>(null);
    const [input, setInput] = useState("");
    const [error, setError] = useState("");
    const [confirmation, setConfirmation] = useState<"remove" | "update" | null>(null);
    const nameRef = useRef<HTMLInputElement>(null);
    const optionRef = useRef<HTMLInputElement>(null);
    const panel = useRef<HTMLDetailsElement>(null);

    function start(attribute?: Attribute) {
        setEdit({
            previous: attribute?.name, name: attribute?.name || "",
            values: attribute?.values.map(value => ({ original: value, value })) ?? [],
        });
        onEditing(true);
        setConfirmation(null);
        setInput("");
        setError("");
        if (panel.current) panel.current.open = true;
        requestAnimationFrame(() => (attribute ? optionRef : nameRef).current?.focus());
    }

    function finish() {
        setEdit(null);
        onEditing(false);
        setConfirmation(null);
        setError("");
    }

    function commit(remove = false) {
        if (!edit) return;
        const existing = attributes.find(a => a.name === edit.previous);
        const removing = existing?.values.some(value => !edit.values.find(option => option.original === value));
        if (!confirmation && (remove || removing)) {
            setConfirmation(remove ? "remove" : "update");
            return;
        }
        try {
            onSave({ ...edit, values: [...edit.values, ...split(input)], remove });
            finish();
        } catch (e) {
            setError((e as Error).message);
            setConfirmation(null);
        }
    }

    function append() {
        if (!edit) return;
        setEdit({ ...edit, values: [...edit.values, ...split(input)] });
        setInput("");
        optionRef.current?.focus();
    }

    const newOptions = edit && !attributes.find(a => a.name === edit.previous)?.values.length
        ? edit.values.length + split(input).length : 0;
    const count = rowCount * newOptions;
    return <details ref={panel} className="group rounded-lg border border-slate-200 bg-[#f5f8fc] text-[#10275c]">
        <summary className="flex cursor-pointer list-none items-center gap-3 px-4 py-4 [&::-webkit-details-marker]:hidden">
            <Layers size={19} aria-hidden />
            <span className="font-semibold">Combinations</span>
            <span className="min-w-0 truncate text-sm text-slate-600">
                {attributes.map(a => a.name).join(" · ")}
            </span>
            <ChevronDown size={18} className="ml-auto shrink-0 group-open:rotate-180" aria-hidden />
        </summary>
        <div className="space-y-2 px-4 pb-4">
            {attributes.map(attribute => <div key={attribute.name} className="flex flex-wrap items-center justify-between gap-3 rounded-md border border-slate-200 bg-white px-4 py-3">
                <div className="min-w-0 flex-1 break-words text-sm">
                    <div className="font-semibold">{attribute.name}</div>
                    <div className="mt-1 text-slate-600">{attribute.values.join(" · ") || "No options yet"}</div>
                </div>
                {!edit && <button type="button" className={secondary} onClick={() => start(attribute)}>
                    <Pencil size={15} aria-hidden /> Edit options
                </button>}
            </div>)}
            {!edit ? <button type="button" className={secondary} onClick={() => start()}>
                <Plus size={16} aria-hidden /> Add Combination
            </button> : <div className="space-y-4 rounded-lg border border-slate-200 bg-white p-4 text-sm"
                onChange={() => { setConfirmation(null); setError(""); }}
                onKeyDown={event => {
                    if (event.key !== "Enter" || !(event.target instanceof HTMLInputElement)) return;
                    event.preventDefault();
                    if (event.target === optionRef.current) append();
                    else optionRef.current?.focus();
                }}>
                <div className="grid items-start gap-4 sm:grid-cols-[1fr_2fr]">
                    <label className="space-y-1.5 font-semibold"><span>Attribute name</span>
                        <input ref={nameRef} className={field} maxLength={255} autoComplete="off" value={edit.name}
                            onChange={e => setEdit({ ...edit, name: e.target.value })} />
                    </label>
                    <div className="space-y-1.5">
                        <label className="block font-semibold" htmlFor="variant-option-input">Options</label>
                        <div className="flex gap-2">
                            <input id="variant-option-input" ref={optionRef} className={field} autoComplete="off" value={input}
                                onChange={e => setInput(e.target.value)} />
                            <button type="button" className={secondary + " shrink-0"} onClick={append}>Add option</button>
                        </div>
                        <p className="text-xs text-slate-600">Separate options with commas or press Enter. You can also add them later.</p>
                        {edit.values.map((v, i) => <div key={i} className="flex items-center gap-2">
                            <input aria-label={"Option " + (i + 1)} className={field} value={v.value}
                                onChange={e => setEdit({ ...edit, values: edit.values.map((opt, j) => i === j ? { ...opt, value: e.target.value } : opt) })} />
                            <button type="button" aria-label={"Remove option " + v.value} className="rounded p-2 text-red-700 hover:bg-red-50"
                                onClick={() => { setConfirmation(null); setEdit({ ...edit, values: edit.values.filter((_, j) => i !== j) }); }}>
                                <X size={17} aria-hidden />
                            </button>
                        </div>)}
                    </div>
                </div>
                {count > 0 && <p aria-live="polite" className="text-sm text-slate-700">
                    <strong>{count} {count === 1 ? "combination" : "combinations"}</strong>
                    {newOptions > 1 && " · The first option keeps existing stock. New combinations start at zero."}
                </p>}
                {error && <p role="alert" className="text-red-800">{error}</p>}
                {confirmation ? <div role="alert" className="flex flex-wrap items-center justify-end gap-2 rounded-md bg-amber-50 p-3">
                    <span className="mr-auto text-amber-950">Removing options can delete combinations and their individual settings.</span>
                    <button type="button" className={secondary} onClick={() => setConfirmation(null)}>Go back</button>
                    <button type="button" className={secondary + " text-red-700"} onClick={() => commit(confirmation === "remove")}>Confirm removal</button>
                </div> : <div className="flex flex-wrap justify-end gap-2">
                    {edit.previous && <button type="button" className="mr-auto font-semibold text-red-700" onClick={() => commit(true)}>Remove attribute</button>}
                    <button type="button" className={secondary} onClick={finish}>Cancel</button>
                    <button type="button" className="rounded-md bg-[#10275c] px-4 py-2 font-semibold text-white hover:bg-[#193975]" onClick={() => commit()}>
                        {edit.previous ? "Save changes" : "Save attribute"}
                    </button>
                </div>}
            </div>}
        </div>
    </details>;
}
