import { useEffect, useLayoutEffect, useRef, useState, type FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import { Eye, EyeOff, Lock, Mail, ShieldCheck } from "lucide-react";
import { apiFetch, type ApiError } from "@/lib/api";
import { adminPassword, passwordHint } from "@/lib/adminPassword";
import type { AdminChallenge, AdminSession } from "@/types/api";

const primary = "flex min-h-11 w-full items-center justify-center rounded-md bg-[#10275c] px-4 py-3 text-sm font-semibold text-white shadow-sm hover:bg-[#183977] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#10275c] disabled:opacity-50";
const link = "text-sm font-semibold text-[#14588e] underline-offset-4 hover:underline focus-visible:underline";
const label = "block text-sm font-medium text-[#10275c]";
const input = "mt-2 block min-h-11 w-full rounded-md border border-slate-300 px-3 py-2 text-base shadow-sm focus:border-[#14588e] focus:ring-1 focus:ring-[#14588e]";

function emailLink() {
    const match = /^#(activation|invite)=([a-f0-9]{32})$/.exec(window.location.hash);
    return match ? { kind: match[1], code: match[2] } : null;
}

function Invitation({ loading, accept, cancel }: { loading: boolean; accept: () => void; cancel: () => void }) {
    return (
        <div className="space-y-5 text-sm text-slate-700">
            <p>You’ve been invited to Midia Admin. Have your authenticator app ready to scan a QR code, then choose your password.</p>
            <p>Once you accept, you’ll have five minutes to finish setup. This invitation works once.</p>
            <button type="button" disabled={loading} className={primary} onClick={accept}>
                {loading ? "Checking invitation…" : "Accept invitation"}
            </button>
            <button type="button" disabled={loading} className={link + " w-full"} onClick={cancel}>Back to sign in</button>
        </div>
    );
}

function Credentials({ loading, submit }: { loading: boolean; submit: (email: string, password: string) => void }) {
    const [email, setEmail] = useState("");
    const [password, setPassword] = useState("");
    const [emailEditable, setEmailEditable] = useState(false);
    const [passwordEditable, setPasswordEditable] = useState(false);
    const [showPassword, setShowPassword] = useState(false);

    function handleLogin(event: FormEvent) {
        event.preventDefault();
        if (!loading && emailEditable && passwordEditable && email.trim() && password) submit(email.trim(), password);
    }

    return (
        <form method="post" aria-busy={loading} onSubmit={handleLogin} autoComplete="off" className="space-y-5">
            <div>
                <label htmlFor="admin-login-email" className="block text-sm font-medium text-[#10275c]">Email Address</label>
                <div className="relative mt-2 rounded-md shadow-sm">
                    <div className="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3">
                        <Mail className="h-5 w-5 text-gray-400" />
                    </div>
                    <input
                        id="admin-login-email"
                        name="email"
                        type="email"
                        required
                        // Keep saved credentials from filling the form before the user enters a field.
                        readOnly={!emailEditable}
                        onPointerDown={() => setEmailEditable(true)}
                        onFocus={() => setEmailEditable(true)}
                        value={email}
                        onChange={(e) => setEmail(e.target.value)}
                        className="block w-full rounded-md border-0 py-2.5 pl-10 ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-inset focus:ring-[#22a3e6] sm:text-sm sm:leading-6"
                        placeholder="Enter your email address"
                        autoComplete="off"
                    />
                </div>
            </div>

            <div>
                <label htmlFor="admin-login-password" className="block text-sm font-medium text-[#10275c]">Password</label>
                <div className="relative mt-2 rounded-md shadow-sm">
                    <div className="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3">
                        <Lock className="h-5 w-5 text-gray-400" />
                    </div>
                    <input
                        id="admin-login-password"
                        name="password"
                        type={showPassword ? "text" : "password"}
                        required
                        readOnly={!passwordEditable}
                        onPointerDown={() => setPasswordEditable(true)}
                        onFocus={() => setPasswordEditable(true)}
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                        className="block w-full rounded-md border-0 py-2.5 pl-10 pr-10 ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-inset focus:ring-[#22a3e6] sm:text-sm sm:leading-6"
                        placeholder="Enter your password"
                        autoComplete="off"
                    />
                    <button
                        type="button"
                        aria-label={showPassword ? "Hide password" : "Show password"}
                        className="absolute inset-y-0 right-0 flex items-center pr-3"
                        onClick={() => setShowPassword(!showPassword)}
                    >
                        {showPassword ? (
                            <EyeOff className="h-5 w-5 text-gray-400" />
                        ) : (
                            <Eye className="h-5 w-5 text-gray-400" />
                        )}
                    </button>
                </div>
            </div>

            <button
                type="submit"
                disabled={loading || !emailEditable || !passwordEditable || !email.trim() || !password}
                className={primary}
            >
                {loading ? "Checking…" : "Sign in"}
            </button>
            <div className="text-center"><Link to="/admin/forgot-password" className={link}>Forgot password?</Link></div>
        </form>
    );
}

function Setup({ challenge }: { challenge: Extract<AdminChallenge, { step: "enrol" }> }) {
    return (
        <div className="space-y-3 text-sm text-slate-700">
            <p>In your authenticator app, add a new account and scan this QR code or enter the setup key. Keep both private.</p>
            {challenge.qr_code && <img src={challenge.qr_code} alt="Scan in your authenticator app" width={184} height={184} className="mx-auto" />}
            {challenge.setup_key && <details className="rounded-md bg-slate-50 p-3" open={!challenge.qr_code}>
                <summary className="cursor-pointer font-medium text-[#10275c]">Manual setup key</summary>
                <code className="mt-2 block select-all break-all tracking-wide">{challenge.setup_key}</code>
            </details>}
        </div>
    );
}

type VerifyPayload = {
    code: string;
    new_password?: string;
    new_password_confirmation?: string;
} | { activation_code: string };

function ChallengeForm({ challenge, loading, cancel, submit, report, sendEmail, emailState }: {
    challenge: AdminChallenge;
    loading: boolean;
    cancel: () => void;
    submit: (payload: VerifyPayload) => void;
    report: (message: string) => void;
    sendEmail: () => void;
    emailState: "idle" | "sending" | "sent";
}) {
    const [recovery, setRecovery] = useState(false);
    const activation = challenge.step === "activation";
    const hasEmail = activation && (challenge.activation_sent || emailState === "sent");
    const rotate = !activation && challenge.password_change_required;
    const codeName = activation ? "Activation code" : recovery ? "Recovery code" : "Authenticator code";

    function handleCode(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (loading) return;
        const fields = new FormData(event.currentTarget);
        const code = String(fields.get("code") || "").trim();
        if (!code) return report("Enter your code.");
        if (activation) return submit({ activation_code: code });
        if (!recovery && !/^\d{6}$/.test(code)) return report("Enter the six digits shown in your authenticator app.");
        const payload: VerifyPayload = { code };
        if (rotate) {
            const result = adminPassword.safeParse(fields.get("new_password"));
            if (!result.success) return report(result.error.issues[0].message);
            if (result.data !== fields.get("new_password_confirmation")) return report("The new passwords do not match.");
            payload.new_password = result.data;
            payload.new_password_confirmation = result.data;
        }
        submit(payload);
    }

    if (activation && challenge.activation_allowed === false) {
        return (
            <div className="space-y-5 text-sm text-slate-700">
                <p>Your account needs a job role before you can set up your authenticator. Ask a manager to approve your access and send your activation email.</p>
                <button type="button" className={primary} onClick={cancel}>Back to sign in</button>
            </div>
        );
    }

    return (
        <form method="post" autoComplete="off" aria-busy={loading} onSubmit={handleCode} className="space-y-5">
            {challenge.step === "enrol" ? <Setup challenge={challenge} /> : activation ?
                <div className="space-y-3 rounded-lg bg-slate-50 p-4 text-sm text-slate-700">
                    <p id="code-help" role="status">{hasEmail
                        ? <><strong>{emailState === "sent" ? "New email sent." : "Check your inbox."}</strong> Paste the code below or open the email link and sign in again. Each code lasts 15 minutes. Only the latest code works.</>
                        : "Enter your one-time code or request an email to set up your authenticator."}</p>
                    <button type="button" disabled={loading} className={link + " flex items-center gap-2 disabled:opacity-50"} onClick={sendEmail}>
                        <Mail className="h-4 w-4" aria-hidden="true" />
                        {emailState === "sending" ? "Sending…" : hasEmail ? "Resend activation email" : "Send activation email"}
                    </button>
                </div> :
                <p id="code-help" className="text-sm text-slate-700">
                    {recovery ? "Enter one unused code from the recovery codes you saved when you set up your account."
                            : "Open your authenticator app and enter the six-digit code for Midia Admin."}
                </p>}
            <div>
                <label className={label} htmlFor="login-code">{codeName}</label>
                <input key={codeName} id="login-code" name="code" type="text" required disabled={loading}
                    aria-describedby={challenge.step === "enrol" ? undefined : "code-help"}
                    inputMode={activation || recovery ? "text" : "numeric"} autoComplete="one-time-code"
                    spellCheck={false} autoCapitalize="none" className={input + " font-mono tracking-wider"} />
                {challenge.step === "verify" && <button type="button" disabled={loading} className={link + " mt-3"}
                    onClick={() => { setRecovery(!recovery); report(""); }}>
                    {recovery ? "Use my authenticator app" : "Use a recovery code"}
                </button>}
                {recovery && <p className="mt-3 text-sm text-slate-600">Lost your authenticator and recovery codes? Contact your manager to verify your identity and request a new setup link.</p>}
            </div>
            {rotate && <fieldset disabled={loading} className="space-y-3">
                <legend className="font-semibold text-[#10275c]">{challenge.step === "enrol" ? "Choose a new password" : "Update your password to continue"}</legend>
                <p id="password-hint" className="text-sm text-slate-600">{passwordHint}</p>
                <label className={label}>New password
                    <input name="new_password" type="password" required autoComplete="new-password" aria-describedby="password-hint" className={input} />
                </label>
                <label className={label}>Confirm new password
                    <input name="new_password_confirmation" type="password" required autoComplete="new-password" className={input} />
                </label>
            </fieldset>}
            <button type="submit" disabled={loading} className={primary}>
                {loading && emailState !== "sending" ? "Checking…" : activation ? "Continue to setup" : "Verify and sign in"}
            </button>
            <button type="button" disabled={loading} className={link + " w-full"} onClick={cancel}>Cancel and start again</button>
        </form>
    );
}

function RecoveryCodes({ codes, done }: { codes: string[]; done: () => void }) {
    const [saved, setSaved] = useState(false);
    return (
        <div className="space-y-5 text-sm text-slate-700">
            <p>Save these codes in a password manager or another secure place. Each code works once if you lose your authenticator. You will only see them here.</p>
            <ul aria-label="Recovery codes" className="grid grid-cols-1 gap-2 rounded-lg bg-slate-50 p-4 text-center font-mono text-[#10275c] sm:grid-cols-2">
                {codes.map((code, index) => <li key={index} className="break-all">{code}</li>)}
            </ul>
            <label className="flex items-start gap-2 font-medium">
                <input type="checkbox" checked={saved} onChange={event => setSaved(event.target.checked)} className="mt-0.5 h-4 w-4" />
                I’ve saved my recovery codes securely
            </label>
            <button type="button" className={primary} disabled={!saved} onClick={done}>Continue to dashboard</button>
        </div>
    );
}

const titles = {
    login: "Midia Admin",
    invite: "Set up your staff account",
    approval: "Approval required",
    activation: "Activate your account",
    enrol: "Set up your authenticator",
    verify: "Verify your sign-in",
    saved: "Save your recovery codes",
};

function validChallenge(response: AdminChallenge, activating: boolean): boolean {
    if (!response || typeof response.challenge !== "string" || !response.challenge ||
        typeof response.password_change_required !== "boolean") return false;
    if (!activating) return response.step === "activation" || response.step === "verify";
    if (response.step !== "enrol") return false;
    const { qr_code, setup_key } = response;
    return Boolean(qr_code || setup_key) && (!qr_code || /^data:image\/png;base64,[A-Za-z0-9+/]+={0,2}$/.test(qr_code))
        && (!setup_key || /^[A-Z2-7]+=*$/i.test(setup_key));
}

export default function AdminLogin() {
    const [proof, setProof] = useState<ReturnType<typeof emailLink>>(null);
    const [acceptedInvite, setAcceptedInvite] = useState(false);
    const [emailState, setEmailState] = useState<"idle" | "sending" | "sent">("idle");
    const [challenge, setChallenge] = useState<AdminChallenge | null>(null);
    const [codes, setCodes] = useState<string[]>([]);
    const [error, setError] = useState("");
    const [loading, setLoading] = useState(false);
    const heading = useRef<HTMLHeadingElement>(null);
    const pending = useRef<AbortController | null>(null);
    const navigate = useNavigate();
    const step = codes.length ? "saved" : proof?.kind === "invite" ? "invite" :
        challenge?.step === "activation" && challenge.activation_allowed === false ? "approval" : challenge?.step ?? "login";

    useLayoutEffect(() => {
        // A link pasted into an open login tab may only change its URL fragment.
        function consumeLink() {
            const { pathname, search, hash } = window.location;
            if (!/^#(activation|invite)=/.test(hash)) return;
            const next = emailLink();
            window.history.replaceState(window.history.state, "", pathname + search);
            pending.current?.abort();
            pending.current = null;
            setLoading(false);
            restart(next ? "" : "This email link is incomplete. Open the latest email or ask your manager for a new link.");
            setProof(next);
        }
        consumeLink();
        window.addEventListener("hashchange", consumeLink);
        return () => window.removeEventListener("hashchange", consumeLink);
    }, []);

    useEffect(() => {
        heading.current?.focus();
    }, [step]);

    useEffect(() => {
        // A restored browser history entry should start with a fresh challenge.
        const restore = (event: PageTransitionEvent) => {
            if (event.persisted) window.location.reload();
        };
        window.addEventListener("pageshow", restore);
        return () => {
            window.removeEventListener("pageshow", restore);
            pending.current?.abort();
        };
    }, []);

    function restart(message = "") {
        setProof(null);
        setAcceptedInvite(false);
        setEmailState("idle");
        setChallenge(null);
        setCodes([]);
        setError(message);
    }

    function finish() {
        setCodes([]);
        navigate("/admin", { replace: true });
    }

    async function submit(data: { email: string; password: string } | VerifyPayload | "send" | "invite") {
        if (pending.current) return;
        const controller = new AbortController();
        pending.current = controller;
        setLoading(true);
        setError("");
        const sentPreviously = emailState === "sent";
        let activating = false;
        async function post<T>(path: string, body: object, status: number): Promise<T> {
            const response = await apiFetch<T>(path, {
                method: "POST", cache: "no-store", redirect: "error", signal: controller.signal,
                referrerPolicy: "no-referrer", body: JSON.stringify(body),
            }, status);
            if (controller.signal.aborted) throw new DOMException("Cancelled", "AbortError");
            return response;
        }
        try {
            if (data === "send") {
                if (challenge?.step !== "activation" || challenge.activation_allowed === false) return;
                setEmailState("sending");
                await post("/admin/login/send-activation", { challenge: challenge.challenge }, 200);
                setEmailState("sent");
                return;
            }
            if (data === "invite") {
                if (proof?.kind !== "invite") return;
                const response = await post<AdminChallenge>("/admin/login/accept-invite", { activation_code: proof.code }, 202);
                if (!validChallenge(response, true) || !response.password_change_required) {
                    return restart("Unable to start setup. Ask your manager for a new invitation.");
                }
                setProof(null);
                setAcceptedInvite(true);
                setChallenge(response);
                return;
            }
            let current = challenge;
            if ("email" in data) {
                current = await post<AdminChallenge>("/admin/login", data, 202);
                if (!validChallenge(current, false)) return restart("Unable to start verification. Please sign in again.");
                setProof(null);
                setChallenge(current);
                if (current.step !== "activation" || current.activation_allowed === false || proof?.kind !== "activation") return;
                data = { activation_code: proof.code };
            }
            if (!current) return;
            const body = { challenge: current.challenge, ...data };
            if (current.step === "activation") {
                activating = true;
                const response = await post<AdminChallenge>("/admin/login/activate", body, 202);
                if (!validChallenge(response, true)) return restart("Unable to start verification. Please sign in again.");
                setChallenge(response);
                return;
            }
            const response = await post<AdminSession>("/admin/login/verify", body, 200);
            if (!response?.user?.id) return restart("Unable to confirm your sign-in. Please try again.");
            setChallenge(null);
            if (Array.isArray(response.recovery_codes) && response.recovery_codes.length &&
                response.recovery_codes.every(code => typeof code === "string" && code)) {
                setCodes(response.recovery_codes);
            } else {
                finish();
            }
        } catch (failure) {
            if (controller.signal.aborted) return;
            const { status, field } = failure as ApiError;
            if (data === "send") setEmailState(sentPreviously ? "sent" : "idle");
            if (status === 429) setError("Too many attempts. Wait a moment before trying again.");
            else if (data === "invite" && (status === 410 || status === 422)) {
                restart("This invitation is invalid or expired. Ask your manager for a new one.");
            } else if (status === 410) restart(acceptedInvite
                ? "Setup expired. Ask your manager for a new invitation." : "This sign-in has expired. Please start again.");
            else if (data === "send") setError("We couldn’t send your activation email. Try again later or contact your manager.");
            else if (status === 503 && !challenge && data !== "invite" && !activating) {
                setError("We couldn’t send your activation email. Sign in again shortly or contact your manager.");
            } else if (status === 422 || status === 401) {
                if (activating) setError("This activation code is invalid or expired. Use the latest email or request a new one.");
                else if (!challenge) setError("Check your email address and password.");
                else if (field === "new_password") setError("Choose a different password that meets the requirements.");
                else setError("The code was not accepted. Check it and try again.");
            } else setError("We couldn’t complete your sign-in. Please try again.");
        } finally {
            if (pending.current === controller) {
                pending.current = null;
                setLoading(false);
            }
        }
    }

    return (
        <main className="flex min-h-screen items-center justify-center bg-[#f4f5f7] px-4 py-10">
            <div className="w-full max-w-md rounded-xl bg-white p-6 shadow-lg sm:p-8">
                <div className="mb-6 text-center">
                    {step !== "login" && <ShieldCheck aria-hidden="true" className="mx-auto mb-3 h-8 w-8 text-[#14588e]" />}
                    <h1 ref={heading} tabIndex={-1} className="font-sans text-2xl font-bold text-[#10275c] outline-none">{titles[step]}</h1>
                    {step === "login" && <p className="mt-2 text-sm text-slate-600">
                        {proof?.kind === "activation" ? "Sign in with your existing password to use your activation link." : "Sign in to access your dashboard"}
                    </p>}
                </div>
                {error && <p role="alert" className="mb-4 rounded-md bg-red-50 p-3 text-sm text-red-800">{error}</p>}
                {codes.length ? <RecoveryCodes codes={codes} done={finish} /> :
                    step === "invite" ? <Invitation loading={loading} accept={() => submit("invite")} cancel={() => restart()} /> :
                    challenge ? <ChallengeForm key={challenge.step} challenge={challenge} loading={loading} report={setError}
                        emailState={emailState} sendEmail={() => submit("send")}
                        cancel={() => restart(acceptedInvite ? "Setup cancelled. Ask your manager for a new invitation." : "")} submit={submit} /> :
                        <Credentials loading={loading} submit={(email, password) => submit({ email, password })} />}
            </div>
        </main>
    );
}
