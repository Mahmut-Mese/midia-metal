import type { Changes } from "@/components/admin/ProductChannels";
import { channelNames, type Destination } from "./adminChannels";
import type { PreparationEdits } from "./channelPreparation";
import { newVariantKey } from "./variantOffers";
import type { SizeFacts } from "./channelDefaults";

type DraftTarget = { item_id: string; variant_index?: never } | { item_id?: never; variant_index: number };

export type ProductDraft = {
    token: string;
    inventory_version: number;
    fields: {
        variants?: SizeFacts[];
        channel_changes?: Array<DraftTarget & { channel: Destination; selected: boolean; price_override_pence?: number | null }>;
        preparation_changes?: Array<DraftTarget & Record<string, string | number | null>>;
        [key: string]: unknown;
    };
};

// Rebuild deltas as editable form values, including explicit clears and unchecks.
export function unpackDraft(draft?: ProductDraft) {
    const { channel_changes, preparation_changes, ...fields } = draft?.fields ?? {};
    const changes: Changes = {};
    const edits: PreparationEdits = {};
    if (fields.variants) fields.variants = fields.variants.map(row =>
        row.item_id ? row : { ...row, client_key: newVariantKey() });
    for (const { item_id: id, variant_index, channel, selected, price_override_pence } of channel_changes ?? []) {
        const item_id = id ?? fields.variants[variant_index].client_key;
        changes[item_id + channel] = {
            item_id, channel, selected, price: price_override_pence ? (price_override_pence / 100).toFixed(2) : "",
        };
    }
    for (const { item_id: id, variant_index, ...values } of preparation_changes ?? []) {
        const item_id = id ?? fields.variants[variant_index].client_key;
        edits[item_id] = Object.fromEntries(Object.entries(values).map(([key, value]) => [
            key, value == null ? (key.endsWith("_allocated") ? "all" : "") : key.endsWith("_pence") || key.endsWith("_bps")
                ? (Number(value) / 100).toFixed(2) : String(value),
        ]));
    }
    return { fields, changes, edits };
}

type Outcome = { sku: string; status: "accepted" | "blocked" | "failed" | "approved"; issues: string[] };
export type Publication = { website: boolean; amazon: Outcome[]; other: (Outcome & { channel: Destination })[] };

export function publicationSummary(result: Publication) {
    const messages: string[] = [];
    const accepted = result.amazon.filter(row => row.status === "accepted").length;
    if (accepted) messages.push(`Amazon sandbox accepted ${accepted} test ${accepted === 1 ? "submission" : "submissions"}.`);
    const blocked = result.amazon.filter(row => row.status === "blocked");
    if (blocked.length) {
        const { sku, issues } = blocked[0];
        const reason = issues.includes("Choose a marketplace category.") ? "Choose an Amazon category." : issues[0];
        messages.push(`Amazon UK skipped ${sku}${blocked.length > 1 ? " and " + (blocked.length - 1) + " more" : ""}. ${reason ?? "Check Sales Channels."}`);
    }
    if (result.amazon.some(row => row.status === "failed")) messages.push("Amazon sandbox test failed. Check Sales Channels.");
    for (const channel of new Set(result.other.map(row => row.channel))) {
        const rows = result.other.filter(row => row.channel === channel);
        if (rows.some(row => row.status === "approved")) messages.push(channelNames[channel] + " approved for sandbox sync.");
        const skipped = rows.find(row => row.status !== "approved");
        if (skipped) messages.push(channelNames[channel] + " skipped. " + (skipped.issues[0] || "Check channel access."));
    }
    return messages.join(" ");
}
