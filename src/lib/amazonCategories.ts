import type { CategoryTree } from "./ebayCategories";

// A finished stainless steel sink or filter should not suggest raw bars and sheets.
// Keep material terms for stock metal and for searches typed by the editor.
export function amazonSuggestionTerms(title: string) {
    if (!/\b(?:filters?|sinks?|bowls?|fans?|controllers?|hoods?|canop(?:y|ies)|worktables?|tables?|shelves|grills?|barbecues?|castors?)\b/i.test(title)) {
        return title;
    }
    return title.replace(/\b(?:stainless|steel|brushed|polished|aluminium|galvanised)\b/gi, " ");
}

// UK browse node IDs checked in https://sellermagnet-api.com/amazon-categories/uk.
// These groups and search terms are for Midia editors. Only the chosen ID is saved.
// Do not substitute the fixed US sample returned by Amazon's sandbox product type search.
export const amazonCategories: CategoryTree = {
    stale: false,
    categories: [
        { name: "Kitchen extraction & filters", children: [
            { id: "1350624031", name: "Cooker hood filters", keywords: "mesh baffle grease filters extractor extraction canopy canopies replacement vent range" },
            { id: "10256260031", name: "Commercial range hoods", keywords: "cooker extraction canopy canopies catering overhead" },
            { id: "1350568031", name: "Extractor hood parts & accessories", keywords: "vent spares range cooker" },
            { id: "13528561031", name: "Wall-mounted cooker hoods", keywords: "wall mount chimney" },
            { id: "13528557031", name: "Island cooker hoods", keywords: "ceiling" },
            { id: "13528556031", name: "Integrated cooker hoods", keywords: "built in" },
            { id: "13528560031", name: "Under-cabinet cooker hoods", keywords: "undercabinet" },
        ] },
        { name: "Ventilation & ductwork", children: [
            { id: "49980089031", name: "Ventilation fans", keywords: "extract extractor axial centrifugal inline duct exhaust air fan case cased" },
            { id: "49980839031", name: "Blower fans", keywords: "air mover" },
            { id: "1938404031", name: "Bathroom extractor fans" },
            { id: "10256315031", name: "Motor speed controllers", keywords: "fan inverter regulator variable control" },
            { id: "1938167031", name: "Ducting", keywords: "duct ducts ductwork galvanised galvanized rectangular bends fittings reducers" },
            { id: "1938189031", name: "Air grilles & vents", keywords: "ventilation register louvre diffuser" },
        ] },
        { name: "Sinks & plumbing", children: [
            { id: "1938762031", name: "Kitchen sinks", keywords: "inset bowl bowls rimless weld outer lip undermount sink" },
            { id: "10256286031", name: "Commercial sinks", keywords: "catering sink unit units restaurant kitchen freestanding wash" },
            { id: "49980086031", name: "Kitchen & bar sinks", keywords: "utility" },
            { id: "1938760031", name: "Kitchen sink accessories", keywords: "drainer strainer waste plug" },
            { id: "1938769031", name: "Kitchen sink taps", keywords: "faucet mixer" },
            { id: "12464475031", name: "Pipe fittings", keywords: "plumbing connectors" },
        ] },
        { name: "Catering equipment & worktables", children: [
            { id: "10256306031", name: "Food preparation tables", keywords: "commercial worktables table worktop prep kitchen catering" },
            { id: "10256266031", name: "Food preparation units", keywords: "prep station" },
            { id: "10256288031", name: "Storage shelves & racks", keywords: "kitchen shelving shelf" },
            { id: "4295691031", name: "Charcoal barbecues", keywords: "mangal grill grills kebab skewer bbq" },
            { id: "4295692031", name: "Gas barbecues", keywords: "bbq grill" },
            { id: "19621357031", name: "Portable barbecues", keywords: "bbq camping grill" },
        ] },
        { name: "Sheet metal & raw materials", children: [
            { id: "10257231031", name: "Stainless steel sheets", keywords: "304 430 brushed polished cladding splashback grade circle panel" },
            { id: "10257240031", name: "Steel sheets", keywords: "galvanised galvanized" },
            { id: "10257185031", name: "Aluminium sheets & plates", keywords: "aluminum" },
            { id: "10257229031", name: "Stainless steel bars", keywords: "divider trim trims strips" },
            { id: "10257238031", name: "Steel bars", keywords: "flat bar" },
            { id: "10257237031", name: "Steel angles", keywords: "corner l profile" },
            { id: "10257177031", name: "Wire mesh & cloth", keywords: "woven" },
        ] },
        { name: "Castors, legs & workshop equipment", children: [
            { id: "10257000031", name: "Plate castors", keywords: "caster casters wheel mounting swivel braked" },
            { id: "10257001031", name: "Stem castors", keywords: "caster casters wheel threaded" },
            { id: "10256999031", name: "Ball castors", keywords: "caster casters wheel" },
            { id: "1938452031", name: "Furniture castors", keywords: "caster casters wheels" },
            { id: "1938454031", name: "Furniture legs", keywords: "levelling feet adjustable foot equipment" },
            { id: "10257119031", name: "Workbenches", keywords: "work bench workshop" },
        ] },
    ],
};
