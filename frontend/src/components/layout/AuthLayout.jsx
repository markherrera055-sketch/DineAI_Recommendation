import { SparkleIcon } from '../ui/Icons';
import Logo from '../ui/Logo';

/** Split layout for login and registration, styled after the DineAI search banner. */
export default function AuthLayout({ children }) {
  return (
    <div className="flex min-h-screen flex-col bg-canvas">
      <header className="flex h-[76px] items-center bg-white px-4 sm:px-8">
        <Logo to="/" withTagline />
      </header>

      <main className="flex flex-1 items-center justify-center px-4 py-10 sm:px-8">
        <div className="grid w-full max-w-[1040px] overflow-hidden rounded-2xl border border-line bg-white lg:grid-cols-2">
          <aside className="hidden flex-col justify-between bg-forest p-10 text-white lg:flex">
            <div>
              <p className="flex items-center gap-2 text-sm font-semibold text-lime">
                <SparkleIcon size={16} />
                DineAI
              </p>
              <h2 className="mt-6 text-[34px] leading-tight font-bold tracking-tight">Food that fits you.</h2>
              <p className="mt-3 max-w-sm text-[15px] leading-relaxed text-white/80">
                Discover meals around Oriental Mindoro that match your taste, budget, and location.
              </p>
            </div>

            <div className="mt-10 rounded-xl bg-white/10 p-5" aria-hidden="true">
              <div className="flex items-center gap-4">
                <span className="flex size-14 items-center justify-center rounded-lg bg-tangerine text-2xl">🍗</span>
                <div>
                  <p className="font-semibold">Chicken Inasal House</p>
                  <p className="text-[13px] text-white/70">Bongabong • Filipino • ₱120–₱180</p>
                </div>
              </div>
              <div className="mt-4 flex flex-wrap gap-2 text-xs font-semibold">
                <span className="rounded-full bg-lime px-3 py-1 text-forest">92% match</span>
                <span className="rounded-full bg-white/15 px-3 py-1">Chicken</span>
                <span className="rounded-full bg-white/15 px-3 py-1">Near Bongabong</span>
              </div>
            </div>

            <p className="mt-10 text-[13px] text-white/60">
              For customers and restaurant owners in Oriental Mindoro’s 2nd District.
            </p>
          </aside>

          <section className="px-6 py-10 sm:px-12 sm:py-12">{children}</section>
        </div>
      </main>
    </div>
  );
}
