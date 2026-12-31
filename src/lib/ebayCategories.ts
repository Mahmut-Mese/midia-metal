export type EbayCategory = { name: string; id: string; keywords?: string } | { name: string; children: EbayCategory[] };
export type CategoryTree = { categories: EbayCategory[]; stale: boolean };
export type CategoryChoice = {
    id: string; name: string; path: string; labelWords: string; pathWords: string;
};

const words = (text: string) => text.toLowerCase().normalize("NFKD").replace(/[\u0300-\u036f]/g, "")
    .split(/[^a-z0-9]+/).filter(Boolean);
const searchable = (text: string) => " " + words(text).join(" ") + " ";

export function categoryIndex(tree: CategoryTree) {
    const choices: CategoryChoice[] = [];
    function visit(nodes: EbayCategory[], path: string) {
        for (const node of nodes) {
            if ("children" in node) {
                visit(node.children, path ? path + " › " + node.name : node.name);
            } else {
                choices.push({ ...node, path, pathWords: searchable(path), labelWords: searchable(node.name + " " + (node.keywords ?? "")) });
            }
        }
    }
    visit(tree.categories, "");
    return choices;
}

// Prefer the most specific matches. Product titles contain extra terms like
// brands and model numbers, so partial matches are useful for suggestions.
export function findCategories(choices: CategoryChoice[], text: string, suggest = false) {
    if (/^\d+$/.test(text.trim())) {
        return { matches: choices.filter(row => row.id === text.trim()), related: false };
    }
    const terms = [...new Set(words(text).filter(word => !["a", "and", "the", "in", "for", "with", "of", "to"].includes(word)
        && (!suggest || /^[a-z]{3,}$/.test(word))))].slice(0, 12);
    const found: { row: CategoryChoice; score: number; hits: number }[] = [];
    for (const row of choices) {
        let score = 0, hits = 0;
        for (const term of terms) {
            const word = " " + term;
            if (row.labelWords.includes(word + " ") || row.labelWords.includes(word + "s ")) score += 10;
            else if (term.length >= (suggest ? 4 : 2) && row.labelWords.includes(word)) score += 7;
            else if (row.pathWords.includes(word + " ") || (term.length >= 4 && row.pathWords.includes(word))) score += 3;
            else continue;
            hits++;
        }
        if (!hits || (suggest && score < 7)) continue;
        // Midia sells ventilation and commercial kitchen equipment. Keep equally
        // named computer parts and household products available further down.
        if (row.pathWords.includes(" industrial ")) {
            score++;
            if (row.pathWords.includes(" hvac ") || row.pathWords.includes(" commercial kitchen ")) score += 2;
        }
        found.push({ row, score, hits });
    }
    found.sort((a, b) => b.hits - a.hits || b.score - a.score || a.row.name.localeCompare(b.row.name, "en-GB"));
    const complete = !suggest && found[0]?.hits === terms.length;
    const matches = (complete ? found.filter(result => result.hits === terms.length) : found).map(result => result.row);
    return { matches, related: !complete && !suggest && matches.length > 0 };
}
