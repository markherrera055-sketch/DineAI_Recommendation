import { memo, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router';
import RecommendationCard from '../../components/restaurant/RecommendationCard';
import Badge from '../../components/ui/Badge';
import Button from '../../components/ui/Button';
import { ArrowUpIcon, ArrowUpRightIcon, ListIcon, PlusIcon, SparkleIcon, TrashIcon, XIcon } from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { useAuth } from '../../context/AuthContext';
import { useApiData } from '../../hooks/useApiData';
import { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import { customerApi, SOURCES } from '../../lib/endpoints';
import { formatPrice, formatPriceRange } from '../../lib/restaurants';

const MAX_CONVERSATIONS = 20;
const MAX_MESSAGES = 80;

/**
 * Conversations are kept in this browser only (per signed-in user). The server keeps
 * just the structured search context for each conversation id, never the text.
 */
function storageKey(userId) {
  return `dineai:chats:${userId ?? 'anon'}`;
}

function loadConversations(userId) {
  try {
    const stored = JSON.parse(window.localStorage.getItem(storageKey(userId)) ?? '[]');
    return Array.isArray(stored) ? stored : [];
  } catch {
    return [];
  }
}

function saveConversations(userId, conversations) {
  try {
    window.localStorage.setItem(storageKey(userId), JSON.stringify(conversations.slice(0, MAX_CONVERSATIONS)));
  } catch {
    // Storage full or blocked: the chat still works, it just won't be remembered.
  }
}

function newConversation() {
  const id = window.crypto?.randomUUID?.() ?? `c-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
  return { id, title: 'New chat', messages: [], updatedAt: Date.now() };
}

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

const Message = memo(function Message({ message, onSuggestion, disabled, showSuggestions }) {
  const fromUser = message.from === 'user';

  return (
    <div className={cn('flex flex-col', fromUser && 'items-end')}>
      <div
        className={cn(
          'rounded-xl px-5 py-4 text-[15px] leading-relaxed whitespace-pre-line',
          fromUser ? 'max-w-[520px] bg-forest text-white' : 'max-w-[680px] bg-mint text-ink',
          message.error && 'bg-danger-soft text-danger',
        )}
      >
        <span className="sr-only">{fromUser ? 'You said: ' : 'DineAI said: '}</span>
        {message.text}
      </div>

      {message.context?.active && message.context.summary && message.recommendations?.length > 0 && (
        <p className="mt-2 text-[12px] text-muted">
          Searching: <span className="font-semibold text-forest">{message.context.summary}</span>
        </p>
      )}

      {message.recommendations?.length > 0 && (
        <div className="mt-3 grid w-full gap-4 md:grid-cols-2 xl:grid-cols-3" aria-label="Recommended restaurants">
          {message.recommendations.map((recommendation) => (
            <RecommendationCard key={recommendation.restaurant.id} recommendation={recommendation} source={SOURCES.chatbot} compact />
          ))}
        </div>
      )}

      {message.dishes?.length > 0 && (
        <ul className="mt-3 w-full max-w-[640px] divide-y divide-line rounded-xl border border-line" aria-label="Dishes">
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

      {showSuggestions && message.suggestions?.length > 0 && (
        <div className="mt-3 flex flex-wrap gap-2">
          {message.suggestions.map((suggestion) => (
            <button
              key={suggestion}
              type="button"
              disabled={disabled}
              onClick={() => onSuggestion(suggestion)}
              className="rounded-full border border-line bg-white px-3 py-1.5 text-[12px] font-medium text-forest hover:bg-mint disabled:opacity-50"
            >
              {suggestion}
            </button>
          ))}
        </div>
      )}
    </div>
  );
});

function TypingIndicator() {
  return (
    <div className="flex items-center gap-3" role="status">
      <div className="flex items-center gap-1.5 rounded-xl bg-mint px-5 py-4" aria-hidden="true">
        {[0, 150, 300].map((delay) => (
          <span key={delay} className="size-2 animate-bounce rounded-full bg-forest/70" style={{ animationDelay: `${delay}ms` }} />
        ))}
      </div>
      <span className="text-[13px] text-muted">DineAI is checking the listings…</span>
    </div>
  );
}

/** The starter prompts, shown in the middle of an empty chat (like ChatGPT/Claude). */
function EmptyState({ welcome, suggestions, onPick, disabled }) {
  return (
    <div className="mx-auto flex min-h-full max-w-[720px] flex-col items-center justify-center py-6 text-center">
      <span className="flex size-12 items-center justify-center rounded-full bg-mint text-forest">
        <SparkleIcon size={22} />
      </span>
      <h2 className="mt-4 text-[26px] font-bold tracking-tight">What are you craving today?</h2>
      <p className="mt-2 max-w-[560px] text-[15px] text-muted">{welcome}</p>

      <p className="mt-8 self-start text-[12px] font-semibold tracking-wide text-muted uppercase">Try asking</p>
      <ul className="mt-3 grid w-full gap-3 sm:grid-cols-2">
        {suggestions.map((suggestion) => (
          <li key={suggestion.title}>
            <button
              type="button"
              onClick={() => onPick(suggestion.prompt)}
              disabled={disabled}
              className="relative flex h-full min-h-[84px] w-full flex-col rounded-xl border border-line bg-white px-4 py-3.5 text-left transition-colors hover:border-sage hover:bg-canvas disabled:opacity-60"
            >
              <span className="pr-7 text-[15px] font-semibold">{suggestion.title}</span>
              <span className="mt-1 text-[13px] text-muted">{suggestion.prompt}</span>
              <ArrowUpRightIcon size={14} className="absolute top-4 right-4 text-forest" />
            </button>
          </li>
        ))}
      </ul>
    </div>
  );
}

/** "Try asking" as a menu next to the message box, for use mid-conversation. */
function PromptMenu({ suggestions, onPick, disabled }) {
  const [open, setOpen] = useState(false);
  const wrapperRef = useRef(null);
  const triggerRef = useRef(null);

  useEffect(() => {
    if (!open) return undefined;
    const onPointer = (event) => {
      if (!wrapperRef.current?.contains(event.target)) setOpen(false);
    };
    const onKey = (event) => {
      if (event.key === 'Escape') {
        setOpen(false);
        triggerRef.current?.focus();
      }
    };
    document.addEventListener('pointerdown', onPointer);
    document.addEventListener('keydown', onKey);
    wrapperRef.current?.querySelector('[role="menuitem"]')?.focus();
    return () => {
      document.removeEventListener('pointerdown', onPointer);
      document.removeEventListener('keydown', onKey);
    };
  }, [open]);

  return (
    <div ref={wrapperRef} className="relative">
      <button
        ref={triggerRef}
        type="button"
        onClick={() => setOpen((value) => !value)}
        disabled={disabled}
        aria-haspopup="menu"
        aria-expanded={open}
        aria-label="Try asking: example prompts"
        title="Try asking"
        className={cn(
          'flex size-10 items-center justify-center rounded-lg text-forest hover:bg-mint disabled:opacity-50',
          open && 'bg-mint',
        )}
      >
        <SparkleIcon size={18} />
      </button>

      {open && (
        <div role="menu" aria-label="Try asking" className="absolute bottom-full left-0 z-30 mb-2 w-[min(340px,calc(100vw-48px))] rounded-xl border border-line bg-white p-2 shadow-lg">
          <p className="px-3 pt-1.5 pb-2 text-[12px] font-semibold tracking-wide text-muted uppercase">Try asking</p>
          {suggestions.map((suggestion) => (
            <button
              key={suggestion.title}
              type="button"
              role="menuitem"
              onClick={() => {
                setOpen(false);
                onPick(suggestion.prompt);
              }}
              className="flex w-full flex-col rounded-lg px-3 py-2.5 text-left hover:bg-canvas focus:bg-canvas focus:outline-none"
            >
              <span className="text-[14px] font-semibold">{suggestion.title}</span>
              <span className="text-[13px] text-muted">{suggestion.prompt}</span>
            </button>
          ))}
        </div>
      )}
    </div>
  );
}

/**
 * The DineAI assistant. Laravel understands each message with the DineAI AI service
 * (or its rule-based fallback), keeps the conversation's search context, and answers
 * only from DineAI's live restaurant and menu records.
 */
export default function Chatbot() {
  const { user } = useAuth();
  const { data, error, isLoading } = useApiData('/api/customer/chatbot');
  const [conversations, setConversations] = useState(() => {
    const stored = loadConversations(user?.id);
    return stored.length > 0 ? stored : [newConversation()];
  });
  const [activeId, setActiveId] = useState(() => conversations[0].id);
  const [draft, setDraft] = useState('');
  const [isSending, setIsSending] = useState(false);
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const sendingRef = useRef(false);
  const inputRef = useRef(null);
  const endRef = useRef(null);

  const active = useMemo(() => conversations.find((c) => c.id === activeId) ?? conversations[0], [conversations, activeId]);
  const lastBot = [...active.messages].reverse().find((m) => m.from === 'bot' && !m.error);
  const offline = lastBot?.meta?.analyzer === 'rules';
  const savedChats = useMemo(() => conversations.filter((c) => c.messages.length > 0), [conversations]);

  useEffect(() => {
    saveConversations(user?.id, savedChats);
  }, [savedChats, user?.id]);

  useEffect(() => {
    // An empty chat starts at the top, so the greeting and starter prompts are visible.
    if (active.messages.length > 0) endRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' });
  }, [active.messages.length, isSending]);

  const updateConversation = useCallback((id, update) => {
    setConversations((current) => current.map((c) => (c.id === id ? { ...update(c), updatedAt: Date.now() } : c)).sort((a, b) => b.updatedAt - a.updatedAt));
  }, []);

  const send = useCallback(
    async (text) => {
      const message = text.trim();
      if (!message || sendingRef.current) return;
      sendingRef.current = true;
      setIsSending(true);
      setDraft('');

      const conversationId = active.id;
      updateConversation(conversationId, (c) => ({
        ...c,
        title: c.messages.length === 0 ? message.slice(0, 48) : c.title,
        messages: [...c.messages, { from: 'user', text: message }].slice(-MAX_MESSAGES),
      }));

      try {
        const { data: reply } = await customerApi.sendChatMessage(message, conversationId);
        updateConversation(conversationId, (c) => ({ ...c, messages: [...c.messages, { from: 'bot', text: reply.reply, ...reply }].slice(-MAX_MESSAGES) }));
      } catch (requestError) {
        const described = describeApiError(requestError);
        const text = described.fieldErrors.message ?? (requestError.code === 'ECONNABORTED' ? 'DineAI took too long to answer. Please try again.' : described.message);
        updateConversation(conversationId, (c) => ({ ...c, messages: [...c.messages, { from: 'bot', error: true, text }] }));
      } finally {
        sendingRef.current = false;
        setIsSending(false);
        inputRef.current?.focus();
      }
    },
    [active.id, updateConversation],
  );

  function openConversation(id) {
    if (sendingRef.current) return;
    setActiveId(id);
    setSidebarOpen(false);
  }

  function startNewChat() {
    if (sendingRef.current) return;
    const existingEmpty = conversations.find((c) => c.messages.length === 0);
    if (existingEmpty) {
      setActiveId(existingEmpty.id);
    } else {
      const fresh = newConversation();
      setConversations((current) => [fresh, ...current].slice(0, MAX_CONVERSATIONS));
      setActiveId(fresh.id);
    }
    setSidebarOpen(false);
    inputRef.current?.focus();
  }

  function deleteConversation(id) {
    if (sendingRef.current) return;
    customerApi.forgetChatConversation(id).catch(() => {});
    setConversations((current) => {
      const remaining = current.filter((c) => c.id !== id);
      const next = remaining.length > 0 ? remaining : [newConversation()];
      if (id === activeId) setActiveId(next[0].id);
      return next;
    });
  }

  return (
    // Fills the screen height given by CustomerLayout; only the chat list and messages scroll.
    <div className="flex min-h-0 flex-1 flex-col">
      <PageHeader title="Your food assistant" subtitle="Tell DineAI what you feel like eating — in English, Filipino or Taglish." />

      {isLoading && !data && <LoadingPanel />}
      {error && !data && <ErrorPanel error={error} />}

      {data && (
        <section
          aria-label="DineAI Assistant"
          className="relative mt-4 flex min-h-[360px] flex-1 overflow-hidden rounded-2xl border border-line bg-white sm:mt-5"
        >
          {/* Chat history sidebar: always visible on large screens, a drawer on small ones. */}
          {sidebarOpen && <button type="button" aria-label="Close chat list" onClick={() => setSidebarOpen(false)} className="absolute inset-0 z-20 bg-ink/20 lg:hidden" />}
          <aside
            aria-label="Your chats"
            className={cn(
              'w-[264px] shrink-0 flex-col border-r border-line bg-canvas',
              sidebarOpen ? 'absolute inset-y-0 left-0 z-30 flex shadow-xl lg:static lg:shadow-none' : 'hidden lg:flex',
            )}
          >
            <div className="flex items-center gap-2 p-3">
              <button
                type="button"
                onClick={startNewChat}
                disabled={isSending}
                className="flex flex-1 items-center gap-2 rounded-lg border border-line bg-white px-3 py-2.5 text-[14px] font-semibold text-forest hover:bg-mint disabled:opacity-50"
              >
                <PlusIcon size={14} /> New chat
              </button>
              <button type="button" onClick={() => setSidebarOpen(false)} aria-label="Close chat list" className="rounded-lg p-2 text-muted hover:bg-white lg:hidden">
                <XIcon size={16} />
              </button>
            </div>

            <div className="min-h-0 flex-1 overflow-y-auto px-3 pb-3">
              <p className="px-2 pt-2 pb-1.5 text-[12px] font-semibold tracking-wide text-muted uppercase">Recent</p>
              {savedChats.length === 0 ? (
                <p className="px-2 text-[13px] text-muted">Your conversations will appear here.</p>
              ) : (
                <ul className="space-y-0.5">
                  {savedChats.map((conversation) => (
                    <li key={conversation.id} className="group flex items-center gap-1">
                      <button
                        type="button"
                        onClick={() => openConversation(conversation.id)}
                        disabled={isSending}
                        className={cn(
                          'min-w-0 flex-1 truncate rounded-lg px-2.5 py-2 text-left text-[14px] hover:bg-white disabled:opacity-60',
                          conversation.id === active.id && 'bg-white font-semibold text-forest',
                        )}
                        aria-current={conversation.id === active.id ? 'true' : undefined}
                      >
                        {conversation.title}
                      </button>
                      <button
                        type="button"
                        onClick={() => deleteConversation(conversation.id)}
                        disabled={isSending}
                        className="rounded-lg p-2 text-muted opacity-60 group-hover:opacity-100 hover:bg-white hover:text-danger focus:opacity-100 disabled:opacity-40"
                        aria-label={`Delete chat “${conversation.title}”`}
                      >
                        <TrashIcon size={14} />
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </div>

            <div className="border-t border-line p-4">
              <p className="text-[13px] font-semibold text-forest">How it answers</p>
              <p className="mt-1 text-[12px] leading-snug text-muted">
                DineAI’s trained model works out what you mean; restaurants, dishes, prices and hours come only from live listings. It remembers your search within a
                chat, and says so when something isn’t stored.
              </p>
            </div>
          </aside>

          {/* Conversation */}
          <div className="flex min-w-0 flex-1 flex-col">
            <header className="flex items-center justify-between gap-3 border-b border-line px-4 py-3 sm:px-6">
              <div className="flex min-w-0 items-center gap-2">
                <button type="button" onClick={() => setSidebarOpen(true)} aria-label="Open chat list" className="rounded-lg p-2 text-forest hover:bg-mint lg:hidden">
                  <ListIcon size={18} />
                </button>
                <div className="min-w-0">
                  <h2 className="flex items-center gap-2 text-[17px] font-semibold">
                    <SparkleIcon size={16} className="text-forest" />
                    <span className="truncate">{active.messages.length > 0 ? active.title : 'DineAI Assistant'}</span>
                  </h2>
                  <p className="text-[12px] text-muted">Answers from {data.data.listed_restaurants} listed restaurants and their menus</p>
                </div>
              </div>
              <Badge tone="lime" className="shrink-0 px-3">
                Live data
              </Badge>
            </header>

            {offline && (
              <p className="border-b border-line bg-canvas px-6 py-2 text-[12px] text-muted" role="note">
                The AI model is offline, so DineAI is using basic keyword understanding. Results still come from live listings.
              </p>
            )}

            <div className="min-h-0 flex-1 overflow-y-auto px-4 pt-6 pb-4 sm:px-8" aria-live="polite">
              {active.messages.length === 0 ? (
                <EmptyState welcome={data.data.welcome} suggestions={data.data.suggestions} onPick={send} disabled={isSending} />
              ) : (
                <div className="mx-auto max-w-[980px] space-y-6">
                  {active.messages.map((message, index) => (
                    <Message key={index} message={message} onSuggestion={send} disabled={isSending} showSuggestions={index === active.messages.length - 1} />
                  ))}
                  {isSending && <TypingIndicator />}
                </div>
              )}
              <div ref={endRef} />
            </div>

            <div className="border-t border-line px-4 pt-4 pb-3 sm:px-8">
              <form
                onSubmit={(event) => {
                  event.preventDefault();
                  send(draft);
                }}
                className="mx-auto flex max-w-[980px] items-center gap-2 rounded-xl border border-line bg-white p-1.5 focus-within:border-forest focus-within:ring-2 focus-within:ring-forest/15"
              >
                <PromptMenu suggestions={data.data.suggestions} onPick={send} disabled={isSending} />
                <input
                  ref={inputRef}
                  value={draft}
                  maxLength={500}
                  onChange={(event) => setDraft(event.target.value)}
                  placeholder="Ask about dishes, price, or location..."
                  aria-label="Message DineAI"
                  className="h-11 min-w-0 flex-1 bg-transparent px-2 text-[15px] placeholder:text-muted focus:outline-none"
                />
                <Button type="submit" disabled={isSending || !draft.trim()} aria-label="Send message" className="h-10 px-4">
                  <span className="hidden sm:inline">Send</span> <ArrowUpIcon size={13} />
                </Button>
              </form>
              <p className="mx-auto mt-2 max-w-[980px] text-center text-[11px] text-muted">DineAI answers only from restaurants listed on DineAI. Check with the restaurant for anything not shown.</p>
            </div>
          </div>
        </section>
      )}
    </div>
  );
}
