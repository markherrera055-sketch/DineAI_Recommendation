import Logo from '../ui/Logo';

/** Page shell for the sign-in card: logo header, with the card centred in the remaining space. */
export default function AuthLayout({ children }) {
  return (
    <div className="flex min-h-screen flex-col bg-canvas">
      <header className="flex h-[76px] shrink-0 items-center bg-white px-4 sm:px-8">
        <Logo to="/" withTagline />
      </header>

      <main className="flex flex-1 items-center justify-center px-4 py-8 sm:px-8">{children}</main>
    </div>
  );
}
