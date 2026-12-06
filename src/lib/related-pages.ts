/** Editorial links between distinct buying questions and the public pages that answer them. */
const groups: Array<Array<[string, string]>> = [
  [
    ["/services/wall-cladding", "Stainless steel wall cladding installation"],
    ["/portfolio/kitchen-canopy-and-wall-cladding", "View the serving hatch and fitted wall panels"],
    ["/shop/category/wall-cladding", "Cladding trims and divider bars"],
  ],
  [
    ["/services/canopy-installation", "Canopy installation"],
    ["/portfolio/cooking-line-canopy-installation", "View the cooking-line canopy installation"],
    ["/shop/category/canopies", "Made-to-order extraction canopies"],
    ["/blog/commercial-kitchen-canopies-ductwork", "Planning kitchen canopies and ductwork"],
  ],
  [
    ["/services/custom-fabrication", "Bespoke stainless steel fabrication"],
    ["/portfolio/central-kitchen-pass-and-preparation-island", "View the preparation island and service pass"],
    ["/shop/category/kitchen-worktables", "Made-to-measure worktables"],
  ],
  [
    ["/services/ventilation-systems", "Commercial kitchen ventilation systems"],
    ["/portfolio/cooking-line-canopy-installation", "View the cooking-line canopy installation"],
    ["/blog/commercial-kitchen-canopies-ductwork", "Planning kitchen canopies and ductwork"],
  ],
  [
    ["/shop/category/commercial-kitchen-fans", "Commercial kitchen fans"],
    ["/shop/category/helios-fan", "Helios extractor fans"],
    ["/shop/category/flakt-woods-fans", "Fläkt Woods extractor fans"],
    ["/shop/category/ventilation-components", "Ventilation fans and components"],
  ],
  [
    ["/shop/category/equipment-parts", "Wheels and castors"],
    ["/blog/replacement-castors-equipment-legs", "How to identify castors and equipment feet"],
    ["/get-a-quote", "Request a quotation"],
  ],
  [
    ["/shop/category/helios-gbd-63043-630mm-insulated-gigabox-centrifugal-extract-fan-3-phase", "Helios GBD fan enquiries"],
    ["/shop/category/helios-fan", "Browse Helios extractor fans"],
  ],
];

const articleDestinations: Record<string, [string, string]> = {
  "bespoke-metal-fabrication": ["/services/custom-fabrication", "Discuss a fabrication project"],
  "custom-replacement-metal-parts": ["/get-a-quote", "Send a replacement-part enquiry"],
  "made-to-measure-stainless-steel-worktops": ["/shop/category/sinks-wash-stations", "View sink units and worktop options"],
  "custom-metal-frames-shelves-table-legs": ["/shop/category/kitchen-worktables", "View made-to-measure tables"],
  "metal-welding-repairs": ["/services/custom-fabrication", "Discuss fabrication and welded joints"],
  "custom-metal-brackets-fixings": ["/get-a-quote", "Request a quotation for metalwork"],
  "bespoke-metalwork-cost": ["/get-a-quote", "Request a price for your project"],
  "custom-metalwork-quote": ["/get-a-quote", "Send your project brief"],
};

export function relatedPages(path: string) {
  const result = new Map<string, string>();
  for (const group of groups) {
    if (path === "/get-a-quote" || !group.some(([url]) => path === url)) continue;
    for (const [url, label] of group) {
      if (url !== path && url !== "/shop/category/equipment-parts" &&
          !url.startsWith("/shop/category/helios-gbd-") && url !== "/shop/category/commercial-kitchen-fans") result.set(url, label);
    }
  }
  if (path.startsWith("/blog/")) {
    const article = articleDestinations[path.slice(6)];
    if (article) result.set(...article);
  }
  return Array.from(result, ([href, label]) => ({ href, label }));
}
