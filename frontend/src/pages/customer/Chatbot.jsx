import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router';
import RecommendationCard from '../../components/restaurant/RecommendationCard';
import Badge from '../../components/ui/Badge';
import Button from '../../components/ui/Button';
import { ArrowUpIcon, ArrowUpRightIcon, SparkleIcon } from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel, PageHeader, Spinner } from '../../components/ui/PageStates';
import { useApiData } from '../../hooks/useApiData';
import { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import { customerApi, SOURCES } from '../../lib/endpoints';
import { formatPrice, formatPriceRange } from '../../lib/restaurants';

function Comparison({ rows }) {
  return (
    <div className="mt-4 overflow-x-auto rounded-xl border border-line">
      <table className="w-full min-w-[480px] text-left text-[13px]">
        <thead className="bg-canvas text-[11px] font-semibold tracking-wide text-muted uppercase">
          <tr>
            <th className="px-3 py-2">Restaurant</th>
            <th className="px-3 py-2">Rating</th>
            <th className="px-3 py-2">Dish prices</th>
            <th className="px-3 py-2">Now</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-line">
          {rows.map((row) => (
            <tr key={row.id}>
              <td className="px-3 py-2">
                <Link to={`/restaurants/${row.id}`} state={{ source: SOURCES.chatbot }} className="font-semibold text-forest hover:underline">
                  {row.name}
                </Link>
                <span className="block text-muted">{row.municipality_label}</span>
              </td>
              <td className="px-3 py-2">{row.rating == null ? 'Not rated yet' : `${row.rating}★ (${row.reviews_count})`}</td>
              <td className="px-3 py-2">{formatPriceRange(row.price_range) ?? 'None listed'}</td>
              <td className="px-3 py-2">{row.is_open_now == null ? 'Hours not provided' : row.is_open_now ? 'Open' : 'Closed'}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function Message({ message, onSuggestion }) {
  const fromUser = message.from === 'user';

  return (
    <div className={cn('flex flex-col', fromUser && 'items-end')}>
      <div
        className={cn(
          'rounded-xl px-5 py-4 text-[15px] leading-relaxed whitespace-pre-line',
          fromUser ? 'max-w-[520px] bg-forest text-white' : 'max-w-[640px] bg-mint text-ink',
          message.error && 'bg-danger-soft text-danger',
        )}
      >
        <span className="sr-only">{fromUser ? 'You said: ' : 'DineAI said: '}</span>
        {message.text}
      </div>

      {message.recommendations?.length > 0 && (
        <div className="mt-4 grid w-full gap-4 md:grid-cols-2 xl:grid-cols-3">
          {message.recommendations.map((recommendation) => (
            <RecommendationCard key={recommendation.restaurant.id} recommendation={recommendation} source={SOURCES.chatbot} compact />
          ))}
        </div>
      )}

      {message.dishes?.length > 0 && (
        <ul className="mt-3 w-full max-w-[640px] divide-y divide-line rounded-xl border border-line">
          {message.dishes.map((dish) => (
            <li key={dish.id} className="flex items-center justify-between gap-3 px-4 py-2.5 text-[14px]">
              <span>
                {dish.name}
                <Link to={`/restaurants/${dish.restaurant.id}`} state={{ source: SOURCES.chatbot }} className="block text-[12px] font-semibold text-forest hover:underline">
                  {dish.restaurant.name} · {dish.restaurant.municipality_label}
                </Link>
              </span>
              <span className="font-semibold text-forest">{formatPrice(dish.price)}</span>
            </li>
          ))}
        </ul>
      )}

      {message.comparison?.length > 0 && <Comparison rows={message.comparison} />}

      {message.restaurant && (
        <Button as={Link} to={`/restaurants/${message.restaurant.id}`} state={{ source: SOURCES.chatbot }} size="sm" variant="outline" className="mt-3">
          Open {message.restaurant.name} <ArrowUpRightIcon size={12} />
        </Button>
      )}

      {message.suggestions?.length > 0 && (
        <div className="mt-3 flex flex-wrap gap-2">
          {message.suggestions.map((suggestion) => (
            <button
              key={suggestion}
              type="button"
              onClick={() => onSuggestion(suggestion)}
              className="rounded-full border border-line bg-white px-3 py-1.5 text-[12px] font-medium text-forest hover:bg-mint"
            >
              {suggestion}
            </button>
          ))}
        </div>
      )}
    </div>
  );
}

/**
 * The DineAI assistant. Replies come from Laravel, which answers only from DineAI's
 * restaurant and menu records using the same engine as the Discover feed.
 */
export default function Chatbot() {
  const { data, error, isLoading } = useApiData('/api/customer/chatbot');
  const [messages, setMessages] = useState([]);
  const [draft, setDraft] = useState('');
  const [isSending, setIsSending] = useState(false);
  const inputRef = useRef(null);
  const endRef = useRef(null);

  useEffect(() => {
    endRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' });
  }, [messages, isSending]);

  async function send(text) {
    const message = text.trim();
    if (!message || isSending) return;

    setMessages((current) => [...current, { from: 'user', text: message }]);
    setDraft('');
    setIsSending(true);

    try {
      const { data: reply } = await customerApi.sendChatMessage(message);
      setMessages((current) => [...current, { from: 'bot', text: reply.reply, ...reply }]);
    } catch (requestError) {
      setMessages((current) => [...current, { from: 'bot', error: true, text: describeApiError(requestError).fieldErrors.message ?? describeApiError(requestError).message }]);
    } finally {
      setIsSending(false);
      inputRef.current?.focus();
    }
  }

  return (
    <>
      <PageHeader title="Your food assistant" subtitle="Tell DineAI what you feel like eating." />

      {isLoading && !data && <LoadingPanel />}
      {error && !data && <ErrorPanel error={error} />}

      {data && (
        <div className="mt-7 grid gap-8 lg:grid-cols-[minmax(0,1fr)_340px] xl:grid-cols-[minmax(0,1fr)_380px]">
          <section aria-label="DineAI Assistant conversation" className="flex min-h-[560px] flex-col rounded-2xl border border-line bg-white">
            <header className="-mx-px -mt-px flex items-center justify-between gap-4 rounded-2xl bg-forest px-6 py-[18px] text-white">
              <div>
                <h2 className="flex items-center gap-2.5 text-xl font-semibold">
                  <SparkleIcon size={18} />
                  DineAI Assistant
                </h2>
                <p className="mt-1 text-[13px] text-white/85">Answers from {data.data.listed_restaurants} listed restaurants and their menus</p>
              </div>
              <Badge tone="lime" className="shrink-0 px-3">
                Live data
              </Badge>
            </header>

            <div className="flex-1 space-y-6 overflow-y-auto px-4 pt-6 pb-4 sm:px-[26px]" aria-live="polite">
              <Message message={{ from: 'bot', text: data.data.welcome }} onSuggestion={send} />
              {messages.map((message, index) => (
                <Message key={index} message={message} onSuggestion={send} />
              ))}
              {isSending && <Spinner label="DineAI is checking the listings…" />}
              <div ref={endRef} />
            </div>

            <form
              onSubmit={(event) => {
                event.preventDefault();
                send(draft);
              }}
              className="flex flex-col gap-3 border-t border-line px-4 py-5 sm:flex-row sm:items-center sm:gap-4 sm:px-[26px]"
            >
              <input
                ref={inputRef}
                value={draft}
                maxLength={500}
                onChange={(event) => setDraft(event.target.value)}
                placeholder="Ask about dishes, price, or location..."
                aria-label="Message DineAI"
                className="h-[54px] min-w-0 flex-1 rounded-lg border border-line px-5 text-[15px] placeholder:text-muted focus:border-forest focus:ring-2 focus:ring-forest/15 focus:outline-none"
              />
              <Button type="submit" disabled={isSending || !draft.trim()} className="sm:w-[108px]">
                Send <ArrowUpIcon size={13} />
              </Button>
            </form>
          </section>

          <aside className="flex flex-col self-start rounded-2xl border border-line bg-white p-[26px]">
            <h2 className="text-[26px] font-bold tracking-tight">Try asking</h2>
            <p className="mt-2 text-[15px] text-muted">Describe your preferences naturally.</p>

            <ul className="mt-8 space-y-4">
              {data.data.suggestions.map((suggestion) => (
                <li key={suggestion.title}>
                  <button
                    type="button"
                    onClick={() => send(suggestion.prompt)}
                    disabled={isSending}
                    className="relative flex min-h-[86px] w-full flex-col rounded-xl border border-line px-[18px] pt-4 pb-4 text-left transition-colors hover:border-sage hover:bg-canvas disabled:opacity-60"
                  >
                    <span className="pr-8 text-base font-semibold">{suggestion.title}</span>
                    <span className="mt-2 text-sm text-muted">{suggestion.prompt}</span>
                    <ArrowUpRightIcon size={15} className="absolute top-5 right-5 text-forest" />
                  </button>
                </li>
              ))}
            </ul>

            <div className="mt-8 rounded-xl bg-mint px-[18px] py-3">
              <p className="text-[15px] font-semibold text-forest">How it answers</p>
              <p className="mt-1.5 text-xs leading-snug text-muted">
                Restaurants, dishes, prices and hours come only from DineAI’s listings. If something isn’t stored, the assistant says so instead of guessing.
                When you don’t mention a budget, place or food, it uses your saved preferences.
              </p>
            </div>
          </aside>
        </div>
      )}
    </>
  );
}
