import { fromCentimetres, sizeLabelMeasurements, type DimensionUnit } from '@/lib/dimensions';

export type VariantSelection = {
  option: string;
  value: string;
};

export type SelectedVariantMap = Record<string, VariantSelection>;

export type VariantRecord = Record<string, any>;

const normalizeText = (value: unknown): string => String(value ?? "").trim();

export const stripVariantLabelPrefix = (value: unknown, label: string): string => {
  const text = String(value ?? "").trim();
  if (!text) return "";

  const escapedLabel = label.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
  return text.replace(new RegExp(`^${escapedLabel}(?:\\s*:\\s*|\\s+)`, "i"), "").trim() || text;
};

const uniqueStrings = (values: string[]): string[] => {
  const seen = new Set<string>();

  return values.filter((value) => {
    if (!value || seen.has(value)) {
      return false;
    }

    seen.add(value);
    return true;
  });
};

export const normalizeVariantOptionName = (value: unknown): string => normalizeText(value);

export const getVariantAttributes = (variant: VariantRecord | null | undefined): Record<string, string> => {
  const raw = variant?.attributes;
  if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
    return {};
  }

  return Object.fromEntries(
    Object.entries(raw as Record<string, unknown>)
      .map(([key, value]) => [normalizeVariantOptionName(key), normalizeText(value)])
      .filter(([key, value]) => key && value),
  );
};

// Older generated strings are also the keys used by existing option links and
// baskets. Recognise them exactly, but never recalculate a custom label or key.
function legacyLabelMeasurements(cm: number) {
  if (cm < 1) return sizeLabelMeasurements(cm);
  const millimetres = Math.round(cm * 10);
  return { millimetres, inches: Math.round(millimetres / 25) };
}

function sizeSummary(variant: VariantRecord | null | undefined, unit: DimensionUnit | undefined, measure: typeof sizeLabelMeasurements) {
  const length = Number(variant?.shipping_length_cm ?? 0);
  const width = Number(variant?.shipping_width_cm ?? 0);
  const height = Number(variant?.shipping_height_cm ?? 0);

  if (![length, width, height].every(value => Number.isFinite(value) && value > 0)) {
    return "";
  }

  const { millimetres: widthMm, inches: widthInches } = measure(length);
  const { millimetres: heightMm, inches: heightInches } = measure(width);
  const { millimetres: depthMm, inches: depthInches } = measure(height);

  const displayedLength = unit ? fromCentimetres(length, unit) : widthMm;
  const displayedWidth = unit ? fromCentimetres(width, unit) : heightMm;
  const displayedHeight = unit ? fromCentimetres(height, unit) : depthMm;
  return `H ${displayedWidth} x W ${displayedLength} x D ${displayedHeight}${unit ?? 'mm'} (${heightInches}" x ${widthInches}" x ${depthInches}")`;
}

export const buildVariantSizeSummary = (variant: VariantRecord | null | undefined, unit?: DimensionUnit): string =>
  sizeSummary(variant, unit, sizeLabelMeasurements);

/** Display generated size labels in another unit without changing selection values. */
export const formatVariantDimensionValue = (variant: VariantRecord | null | undefined, unit?: DimensionUnit): string => {
  const value = normalizeText(variant?.value);
  if (!unit) return String(variant?.value ?? '');
  if (!value) return value;
  const originalSummary = buildVariantSizeSummary(variant);
  // Only the exact generated label is convertible; custom text stays literal.
  if (!originalSummary) return value;
  if (value !== `Size : ${originalSummary}` && value !== `Size : ${sizeSummary(variant, undefined, legacyLabelMeasurements)}`) return value;
  return `Size : ${buildVariantSizeSummary(variant, unit)}`;
};

/** Keep order keys intact while presenting corrected measurements to the buyer. */
export const selectedOptionLabel = (option: string, row: VariantRecord) =>
  stripVariantLabelPrefix(formatVariantDimensionValue(row, "mm"), option);

export const isCombinationVariant = (variant: VariantRecord | null | undefined): boolean =>
  Object.keys(getVariantAttributes(variant)).length > 0;

export const getProductVariantMode = (product: {
  variant_mode?: unknown;
  variants?: VariantRecord[] | null;
} | null | undefined): "legacy" | "combination" => {
  const explicitMode = normalizeText(product?.variant_mode).toLowerCase();
  if (explicitMode === "combination") {
    return "combination";
  }

  const variants = Array.isArray(product?.variants) ? product.variants : [];
  return variants.some((variant) => isCombinationVariant(variant)) ? "combination" : "legacy";
};

export const getVariantOptionNames = (product: {
  variant_mode?: unknown;
  variant_options?: unknown;
  variants?: VariantRecord[] | null;
} | null | undefined): string[] => {
  const variants = Array.isArray(product?.variants) ? product.variants : [];

  if (getProductVariantMode(product) === "combination") {
    const explicitOptions = Array.isArray(product?.variant_options)
      ? product.variant_options.map((option) => normalizeVariantOptionName(option)).filter(Boolean)
      : [];
    const attributeOptions = variants.flatMap((variant) => Object.keys(getVariantAttributes(variant)));
    return uniqueStrings([...explicitOptions, ...attributeOptions]);
  }

  return uniqueStrings(
    variants
      .map((variant) => normalizeVariantOptionName(variant?.option))
      .filter(Boolean),
  );
};

export const getSelectedVariantValue = (
  selectedVariants: SelectedVariantMap | Record<string, any> | null | undefined,
  optionName: string,
): string => normalizeText(selectedVariants?.[optionName]?.value);

export const buildSelectedVariantsFromCombination = (
  variant: VariantRecord | null | undefined,
  optionNames: string[],
): SelectedVariantMap => {
  const attributes = getVariantAttributes(variant);

  return Object.fromEntries(
    optionNames
      .map((optionName) => {
        const value = attributes[optionName];
        return value
          ? [optionName, { option: optionName, value } satisfies VariantSelection]
          : null;
      })
      .filter((entry): entry is [string, VariantSelection] => Boolean(entry)),
  );
};

export const findMatchingCombinationVariant = (
  variants: VariantRecord[] | null | undefined,
  selectedVariants: SelectedVariantMap | Record<string, any> | null | undefined,
  optionNames: string[] = [],
): VariantRecord | null => {
  if (!Array.isArray(variants) || variants.length === 0) {
    return null;
  }

  const requiredOptions = optionNames.length > 0
    ? optionNames.map((option) => normalizeVariantOptionName(option)).filter(Boolean)
    : uniqueStrings(variants.flatMap((variant) => Object.keys(getVariantAttributes(variant))));

  if (requiredOptions.length === 0) {
    return variants[0] ?? null;
  }

  const hasCompleteSelection = requiredOptions.every((optionName) => getSelectedVariantValue(selectedVariants, optionName));
  if (!hasCompleteSelection) {
    return null;
  }

  return variants.find((variant) => {
    const attributes = getVariantAttributes(variant);
    return requiredOptions.every((optionName) => attributes[optionName] === getSelectedVariantValue(selectedVariants, optionName));
  }) ?? null;
};

export const resolveSelectedVariantRecord = (
  product: {
    variant_mode?: unknown;
    variant_options?: unknown;
    variants?: VariantRecord[] | null;
  } | null | undefined,
  selectedVariants?: SelectedVariantMap | Record<string, any> | null,
): VariantRecord | null => {
  const variants = Array.isArray(product?.variants) ? product.variants : [];
  const normalizedSelectionValues = Object.values(selectedVariants || {})
    .map((selected) => normalizeText(selected?.value))
    .filter(Boolean);

  if (variants.length === 0) {
    return null;
  }

  if (getProductVariantMode(product) === "combination") {
    if (variants.length === 1 && normalizedSelectionValues.length === 0) {
      return variants[0] ?? null;
    }

    return findMatchingCombinationVariant(variants, selectedVariants, getVariantOptionNames(product));
  }

  if (variants.length === 1) {
    return variants[0] ?? null;
  }

  for (const [option, selected] of Object.entries(selectedVariants || {})) {
    const value = normalizeText(selected?.value);
    if (!value) continue;

    const match = variants.find((variant) => (
      normalizeVariantOptionName(variant?.option) === normalizeVariantOptionName(option)
      && normalizeText(variant?.value) === value
    ));

    if (match) {
      return match;
    }
  }

  return null;
};

export const getCompatibleCombinationVariants = (
  product: {
    variant_mode?: unknown;
    variant_options?: unknown;
    variants?: VariantRecord[] | null;
  } | null | undefined,
  selectedVariants: SelectedVariantMap | Record<string, any> | null | undefined,
  optionToIgnore?: string,
): VariantRecord[] => {
  const variants = Array.isArray(product?.variants) ? product.variants : [];
  const normalizedIgnore = normalizeVariantOptionName(optionToIgnore);
  const optionNames = getVariantOptionNames(product);

  return variants.filter((variant) => {
    const attributes = getVariantAttributes(variant);

    return optionNames.every((optionName) => {
      if (normalizedIgnore && optionName === normalizedIgnore) {
        return true;
      }

      const selectedValue = getSelectedVariantValue(selectedVariants, optionName);
      return !selectedValue || attributes[optionName] === selectedValue;
    });
  });
};

export const getVariantOptionValues = (
  product: {
    variant_mode?: unknown;
    variant_options?: unknown;
    variants?: VariantRecord[] | null;
  } | null | undefined,
  optionName: string,
  selectedVariants?: SelectedVariantMap | Record<string, any> | null,
): string[] => {
  const normalizedOption = normalizeVariantOptionName(optionName);
  const variants = Array.isArray(product?.variants) ? product.variants : [];

  if (getProductVariantMode(product) === "combination") {
    return uniqueStrings(
      getCompatibleCombinationVariants(product, selectedVariants, normalizedOption)
        .map((variant) => getVariantAttributes(variant)[normalizedOption] ?? "")
        .filter(Boolean),
    );
  }

  return uniqueStrings(
    variants
      .filter((variant) => normalizeVariantOptionName(variant?.option) === normalizedOption)
      .map((variant) => normalizeText(variant?.value))
      .filter(Boolean),
  );
};

export const isCompleteVariantSelection = (
  product: {
    variant_mode?: unknown;
    variant_options?: unknown;
    variants?: VariantRecord[] | null;
  } | null | undefined,
  selectedVariants: SelectedVariantMap | Record<string, any> | null | undefined,
): boolean => getVariantOptionNames(product).every((optionName) => Boolean(getSelectedVariantValue(selectedVariants, optionName)));
