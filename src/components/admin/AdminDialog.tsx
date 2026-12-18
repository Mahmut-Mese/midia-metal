import { useRef, type ReactElement } from "react";
import * as Dialog from "@radix-ui/react-dialog";

export const AdminDialogTitle = Dialog.Title;

/** Keep each editor's existing panel layout and let Radix manage nested dialogs. */
export default function AdminDialog({ children, onClose }: { children: ReactElement; onClose: () => void }) {
    const opener = useRef<HTMLElement | null>(null);
    const changed = useRef(false);

    return (
        <Dialog.Root open onOpenChange={open => { if (!open) onClose(); }}>
            <Dialog.Portal>
                <Dialog.Overlay className="fixed inset-0 z-[100] flex items-center justify-center overflow-y-auto bg-black/50 p-4">
                    <Dialog.Content
                        asChild
                        aria-describedby={undefined}
                        onOpenAutoFocus={() => {
                            opener.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
                        }}
                        onCloseAutoFocus={event => {
                            event.preventDefault();
                            if (opener.current?.isConnected) opener.current.focus();
                        }}
                        onInteractOutside={event => event.preventDefault()}
                        onInputCapture={event => {
                            if (event.target instanceof HTMLElement && event.target.closest("form")) changed.current = true;
                        }}
                        onEscapeKeyDown={event => {
                            if (changed.current && !window.confirm("Discard unsaved changes?")) event.preventDefault();
                        }}
                    >
                        {children}
                    </Dialog.Content>
                </Dialog.Overlay>
            </Dialog.Portal>
        </Dialog.Root>
    );
}
