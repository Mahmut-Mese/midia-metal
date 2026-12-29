import { z } from "zod";

export const passwordHint = "Use at least 12 characters and include a punctuation mark or symbol. The limit is 72 bytes, and some characters take more than one byte.";

export const adminPassword = z.string()
    .refine(value => Array.from(value).length >= 12, "Use at least 12 characters.")
    .refine(value => /[\p{P}\p{S}]/u.test(value), "Include a punctuation mark or symbol.")
    .refine(value => new TextEncoder().encode(value).length <= 72, "Use a shorter password. The limit is 72 bytes.");
