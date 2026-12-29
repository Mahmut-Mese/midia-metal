// ---------------------------------------------------------------------------
// API response types — generic wrappers for Laravel API responses
// ---------------------------------------------------------------------------

/** Standard Laravel pagination envelope. */
export interface PaginatedResponse<T> {
  current_page: number;
  data: T[];
  first_page_url: string;
  from: number | null;
  last_page: number;
  last_page_url: string;
  next_page_url: string | null;
  path: string;
  per_page: number;
  prev_page_url: string | null;
  to: number | null;
  total: number;

  /** Laravel sometimes includes link objects. */
  links?: Array<{
    url: string | null;
    label: string;
    active: boolean;
  }>;
}

/** Standard Laravel validation error response (422). */
export interface ValidationErrorResponse {
  message: string;
  errors: Record<string, string[]>;
}

/** Generic error response shape. */
export interface ErrorResponse {
  message: string;
}

/** Generic success message response. */
export interface MessageResponse {
  message: string;
}

export interface AdminUser {
  id: number;
  name: string;
  email: string;
  role: string;
  job_role?: 'manager' | 'catalogue' | 'fulfilment' | 'content' | null;
}

export type AdminChallenge = {
  challenge: string;
  password_change_required: boolean;
} & (
  | { step: 'activation'; activation_allowed?: boolean; activation_sent?: boolean }
  | { step: 'verify' }
  | { step: 'enrol'; qr_code?: string; setup_key?: string }
);

export interface AdminSession {
  user: AdminUser;
  recovery_codes?: string[];
}
