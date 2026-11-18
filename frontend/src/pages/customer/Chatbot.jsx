import { memo, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router';
import RecommendationCard from '../../components/restaurant/RecommendationCard';
import Button from '../../components/ui/Button';
import {
  ArrowUpIcon,
  ArrowUpRightIcon,
  CheckIcon,
  ChevronDownIcon,
  CopyIcon,
  MicIcon,
  NewChatIcon,
  PencilIcon,
  PlusIcon,
  ResetIcon,
  SearchIcon,
  SidebarIcon,
  SparkleIcon,
  SpeakerIcon,
  StopIcon,
  TrashIcon,
  XIcon,
} from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel } from '../../components/ui/PageStates';
import { Avatar } from '../../components/layout/UserMenu';
import { useAuth } from '../../context/AuthContext';
import { useApiData } from '../../hooks/useApiData';
import { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import { customerApi, SOURCES } from '../../lib/endpoints';
import { formatPrice, formatPriceRange } from '../../lib/restaurants';
import { PERSONALIZATION_PATH } from '../../lib/roles';

const MAX_CONVERSATIONS = 20;
const MAX_MESSAGES = 80;
const MAX_LENGTH = 500;
const SIDEBAR_KEY = 'dineai:chat-sidebar-collapsed';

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

function readFlag(key) {
  try {
    return window.localStorage.getItem(key) === '1';
  } catch {
    return false;
  }
}

function writeFlag(key, value) {
  try {
    window.localStorage.setItem(key, value ? '1' : '0');
  } catch {
    // Not remembered; harmless.
  }
}

function newConversation() {
  const id = window.crypto?.randomUUID?.() ?? `c-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
  return { id, title: 'New chat', messages: [], updatedAt: Date.now() };
}

/** Closes a popover on an outside click or Escape. */
function useDismiss(open, close, ref) {
  useEffect(() => {
    if (!open) return undefined;
    const onPointer = (event) => {
      if (!ref.current?.contains(event.target)) close();
    };
    const onKey = (event) => {
      if (event.key === 'Escape') close();
    };
    document.addEventListener('pointerdown', onPointer);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('pointerdown', onPointer);
      document.removeEventListener('keydown', onKey);
    };
  }, [open, close, ref]);
}

const SpeechRecognition = typeof window !== 'undefined' ? (window.SpeechRecognition ?? window.webkitSpeechRecognition) : undefined;
const canSpeak = typeof window !== 'undefined' && 'speechSynthesis' in window;

function speechLang(language) {
  return language === 'tl' ? 'fil-PH' : 'en-PH';
}

/* ------------------------------------------------------------------ messages */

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

function ActionButton({ label, onClick, children, active = false }) {
  return (
    <button
      type="button"
      onClick={onClick}
      aria-label={label}
      title={label}
      aria-pressed={active || undefined}
      className={cn('flex size-8 items-center justify-center rounded-lg text-muted transition-colors hover:bg-canvas hover:text-ink', active && 'bg-canvas text-forest')}
    >
      {children}
    </button>
  );
}

/** Copy, read aloud and (for a failed answer) try again, under each DineAI reply. */
function MessageActions({ message, onRetry }) {
  const [copied, setCopied] = useState(false);
  const [speaking, setSpeaking] = useState(false);

  // Stop reading if the message leaves the screen (chat switched or deleted).
  useEffect(() => {
    if (!speaking) return undefined;
    return () => window.speechSynthesis.cancel();
  }, [speaking]);

  async function copy() {
    try {
      await navigator.clipboard.writeText(message.text);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 1500);
    } catch {
      // Clipboard blocked (e.g. insecure origin): nothing to do.
    }
  }

  function readAloud() {
    const synth = window.speechSynthesis;
    if (speaking) {
      synth.cancel();
      setSpeaking(false);
      return;
    }
    synth.cancel();
    const utterance = new SpeechSynthesisUtterance(message.text);
    utterance.lang = speechLang(message.language);
    const voice = synth.getVoices().find((v) => v.lang.replace('_', '-').startsWith(utterance.lang.slice(0, 2)));
    if (voice) utterance.voice = voice;
    utterance.onend = () => setSpeaking(false);
    utterance.onerror = () => setSpeaking(false);
    setSpeaking(true);
    synth.speak(utterance);
  }

  return (
    <div className="mt-1.5 -ml-1.5 flex items-center gap-0.5">
      {!message.error && (
        <ActionButton label={copied ? 'Copied' : 'Copy'} onClick={copy}>
          {copied ? <CheckIcon size={15} /> : <CopyIcon size={15} />}
        </ActionButton>
      )}
      {!message.error && canSpeak && (
        <ActionButton label={speaking ? 'Stop reading' : 'Read aloud'} onClick={readAloud} active={speaking}>
          {speaking ? <StopIcon size={14} /> : <SpeakerIcon size={16} />}
        </ActionButton>
      )}
      {onRetry && (
        <ActionButton label="Try again" onClick={onRetry}>
          <ResetIcon size={15} />
        </ActionButton>
      )}
    </div>
  );
}

function BotAvatar() {
  return (
    <span className="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-full border border-line bg-white text-forest" aria-hidden="true">
      <SparkleIcon size={15} />
    </span>
  );
}

const Message = memo(function Message({ message, isLast, disabled, onSuggestion, onRetry }) {
  if (message.from === 'user') {
    return (
      <div className="flex justify-end">
        <p className="max-w-[85%] rounded-3xl bg-mint px-5 py-2.5 text-[15px] leading-relaxed break-words whitespace-pre-line text-ink sm:max-w-[75%]">
          <span className="sr-only">You said: </span>
          {message.text}
        </p>
      </div>
    );
  }

  return (
    <div className="flex gap-3 sm:gap-4">
      <BotAvatar />
      <div className="min-w-0 flex-1">
        <p className={cn('pt-1 text-[15px] leading-7 break-words whitespace-pre-line text-ink', message.error && 'text-danger')}>
          <span className="sr-only">DineAI said: </span>
          {message.text}
        </p>

        {message.context?.active && message.context.summary && message.recommendations?.length > 0 && (
          <p className="mt-2 text-[12px] text-muted">
            Searching: <span className="font-semibold text-forest">{message.context.summary}</span>
          </p>
        )}

        {message.recommendations?.length > 0 && (
          <div className="mt-3 grid gap-4 sm:grid-cols-2" aria-label="Recommended restaurants">
            {message.recommendations.map((recommendation) => (
              <RecommendationCard key={recommendation.restaurant.id} recommendation={recommendation} source={SOURCES.chatbot} compact />
            ))}
          </div>
        )}

        {message.dishes?.length > 0 && (
          <ul className="mt-3 divide-y divide-line rounded-xl border border-line" aria-label="Dishes">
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
          <Button as={Link} to={`/restaurants/${message.restaurant.id}`} state={{ source: SOURCES.chatbot }} size="sm" variant="outline" className="mt-3 rounded-full">
            Open {message.restaurant.name} <ArrowUpRightIcon size={12} />
          </Button>
        )}

        <MessageActions message={message} onRetry={isLast && message.error && !disabled ? onRetry : undefined} />

        {isLast && message.suggestions?.length > 0 && (
          <div className="mt-2 flex flex-wrap gap-2">
            {message.suggestions.map((suggestion) => (
              <button
                key={suggestion}
                type="button"
                disabled={disabled}
                onClick={() => onSuggestion(suggestion)}
                className="rounded-full border border-line bg-white px-3.5 py-1.5 text-[13px] text-ink transition-colors hover:border-sage hover:bg-canvas disabled:opacity-50"
              >
                {suggestion}
              </button>
            ))}
          </div>
        )}
      </div>
    </div>
  );
});

function TypingIndicator() {
  return (
    <div className="flex gap-3 sm:gap-4" role="status">
      <BotAvatar />
      <div className="flex items-center gap-2 pt-1.5">
        <span className="flex items-center gap-1" aria-hidden="true">
          {[0, 150, 300].map((delay) => (
            <span key={delay} className="size-1.5 animate-bounce rounded-full bg-forest/70" style={{ animationDelay: `${delay}ms` }} />
          ))}
        </span>
        <span className="text-[13px] text-muted">Checking the listings…</span>
      </div>
    </div>
  );
}

/* ------------------------------------------------------------------ composer */

/** Example prompts behind the composer's "+" button. */
function PromptMenu({ suggestions, onPick, disabled }) {
  const [open, setOpen] = useState(false);
  const wrapperRef = useRef(null);
  const close = useCallback(() => setOpen(false), []);
  useDismiss(open, close, wrapperRef);

  useEffect(() => {
    if (open) wrapperRef.current?.querySelector('[role="menuitem"]')?.focus();
  }, [open]);

  return (
    <div ref={wrapperRef} className="relative">
      <button
        type="button"
        onClick={() => setOpen((value) => !value)}
        disabled={disabled}
        aria-haspopup="menu"
        aria-expanded={open}
        aria-label="Example prompts"
        title="Example prompts"
        className={cn('flex size-10 items-center justify-center rounded-full text-ink transition-colors hover:bg-canvas disabled:opacity-50', open && 'bg-canvas')}
      >
        <PlusIcon size={18} />
      </button>

      {open && (
        <div role="menu" aria-label="Try asking" className="absolute bottom-full left-0 z-30 mb-2 w-[min(340px,calc(100vw-48px))] rounded-2xl border border-line bg-white p-2 shadow-lg">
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
              className="flex w-full flex-col rounded-xl px-3 py-2.5 text-left hover:bg-canvas focus:bg-canvas focus:outline-none"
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

/** Voice input through the browser's speech recognition (hidden where unsupported). */
function useVoiceInput(onText) {
  const [listening, setListening] = useState(false);
  const recognitionRef = useRef(null);

  useEffect(() => () => recognitionRef.current?.abort(), []);

  const toggle = useCallback(
    (baseText) => {
      if (recognitionRef.current) {
        recognitionRef.current.stop();
        return;
      }
      const recognition = new SpeechRecognition();
      const language = navigator.language?.toLowerCase() ?? '';
      recognition.lang = language.startsWith('fil') || language.startsWith('tl') ? 'fil-PH' : 'en-PH';
      recognition.interimResults = true;
      recognition.continuous = false;
      const prefix = baseText.trim() ? `${baseText.trim()} ` : '';
      recognition.onresult = (event) => {
        const transcript = Array.from(event.results, (result) => result[0].transcript).join('');
        onText((prefix + transcript).slice(0, MAX_LENGTH));
      };
      recognition.onend = () => {
        recognitionRef.current = null;
        setListening(false);
      };
      recognition.onerror = recognition.onend;
      recognitionRef.current = recognition;
      setListening(true);
      recognition.start();
    },
    [onText],
  );

  return { supported: Boolean(SpeechRecognition), listening, toggle };
}

function Composer({ value, onChange, onSubmit, disabled, suggestions, inputRef, placeholder }) {
  const voice = useVoiceInput(onChange);
  const canSend = !disabled && value.trim().length > 0;

  // Grow with the text up to ~8 lines, then scroll.
  useLayoutEffect(() => {
    const element = inputRef.current;
    if (!element) return;
    element.style.height = 'auto';
    element.style.height = `${Math.min(element.scrollHeight, 200)}px`;
  }, [value, inputRef]);

  return (
    <form
      onSubmit={(event) => {
        event.preventDefault();
        if (canSend) onSubmit(value);
      }}
      className="flex items-end gap-1 rounded-[28px] border border-line bg-white p-2 shadow-[0_2px_14px_rgba(31,43,37,0.07)] transition-shadow focus-within:border-sage focus-within:shadow-[0_2px_18px_rgba(25,95,73,0.12)]"
    >
      <PromptMenu suggestions={suggestions} onPick={onSubmit} disabled={disabled} />
      <textarea
        ref={inputRef}
        rows={1}
        value={value}
        maxLength={MAX_LENGTH}
        onChange={(event) => onChange(event.target.value)}
        onKeyDown={(event) => {
          if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
            event.preventDefault();
            if (canSend) onSubmit(value);
          }
        }}
        placeholder={placeholder}
        aria-label="Message DineAI"
        className="max-h-[200px] min-h-10 min-w-0 flex-1 resize-none bg-transparent px-2 py-2 text-[15px] leading-6 placeholder:text-muted focus:outline-none"
      />
      {voice.supported && (
        <button
          type="button"
          onClick={() => voice.toggle(value)}
          disabled={disabled}
          aria-pressed={voice.listening}
          aria-label={voice.listening ? 'Stop voice input' : 'Voice input'}
          title={voice.listening ? 'Stop voice input' : 'Voice input (uses your browser’s speech service)'}
          className={cn(
            'flex size-10 shrink-0 items-center justify-center rounded-full text-ink transition-colors hover:bg-canvas disabled:opacity-50',
            voice.listening && 'animate-pulse bg-tangerine/15 text-tangerine hover:bg-tangerine/20',
          )}
        >
          <MicIcon size={18} />
        </button>
      )}
      <button
        type="submit"
        disabled={!canSend}
        aria-label="Send message"
        title="Send (Enter)"
        className="flex size-10 shrink-0 items-center justify-center rounded-full bg-forest text-white transition-colors hover:bg-forest-deep disabled:bg-line disabled:text-muted"
      >
        {disabled ? <span className="size-4 animate-spin rounded-full border-2 border-current border-t-transparent" aria-hidden="true" /> : <ArrowUpIcon size={16} />}
      </button>
    </form>
  );
}

const DISCLAIMER = 'DineAI answers only from restaurants listed on DineAI. Check important details with the restaurant.';

/** A new chat: the greeting, the message box in the middle and starter prompts. */
function EmptyState({ name, welcome, suggestions, onPick, composer }) {
  return (
    <div className="mx-auto flex min-h-full w-full max-w-3xl flex-col justify-center px-4 py-8 sm:px-6">
      <div className="text-center">
        <span className="inline-flex size-12 items-center justify-center rounded-full bg-mint text-forest">
          <SparkleIcon size={22} />
        </span>
        <h2 className="mt-4 text-[26px] font-semibold tracking-tight sm:text-[30px]">{name ? `What are you craving, ${name}?` : 'What are you craving today?'}</h2>
        <p className="mx-auto mt-2 max-w-[560px] text-[15px] text-muted">{welcome}</p>
      </div>

      <div className="mt-7">{composer}</div>

      <ul className="mt-4 grid gap-2.5 sm:grid-cols-2" aria-label="Try asking">
        {suggestions.map((suggestion) => (
          <li key={suggestion.title}>
            <button
              type="button"
              onClick={() => onPick(suggestion.prompt)}
              className="group flex h-full w-full items-start justify-between gap-3 rounded-2xl border border-line bg-white px-4 py-3 text-left transition-colors hover:border-sage hover:bg-canvas"
            >
              <span>
                <span className="block text-[14px] font-semibold">{suggestion.title}</span>
                <span className="mt-0.5 block text-[13px] text-muted">{suggestion.prompt}</span>
              </span>
              <ArrowUpRightIcon size={14} className="mt-1 shrink-0 text-muted transition-colors group-hover:text-forest" />
            </button>
          </li>
        ))}
      </ul>

      <p className="mt-6 text-center text-[12px] text-muted">{DISCLAIMER}</p>
    </div>
  );
}

/* ------------------------------------------------------------------ sidebar */

function RenameInput({ initial, onDone, className }) {
  const [value, setValue] = useState(initial);
  const doneRef = useRef(false);
  // Enter/Escape unmount the input, which can also fire blur; only finish once.
  const finish = (save) => {
    if (doneRef.current) return;
    doneRef.current = true;
    onDone(save ? value.trim().slice(0, 80) : null);
  };

  return (
    <input
      autoFocus
      value={value}
      onChange={(event) => setValue(event.target.value)}
      onFocus={(event) => event.target.select()}
      onBlur={() => finish(true)}
      onKeyDown={(event) => {
        if (event.key === 'Enter') finish(true);
        if (event.key === 'Escape') finish(false);
      }}
      aria-label="Chat name"
      className={cn('min-w-0 rounded-lg border border-sage bg-white px-2.5 py-1.5 text-[14px] focus:outline-none', className)}
    />
  );
}

function SidebarButton({ icon, children, onClick, disabled, active }) {
  return (
    <button
      type="button"
      onClick={onClick}
      disabled={disabled}
      className={cn(
        'flex w-full items-center gap-3 rounded-xl px-3 py-2 text-[14px] text-ink transition-colors hover:bg-mint/70 disabled:opacity-50',
        active && 'bg-mint/70',
      )}
    >
      <span className="text-ink/80">{icon}</span>
      {children}
    </button>
  );
}

function ChatSidebar({ user, chats, activeId, busy, onNew, onOpen, onDelete, onRename, renamingId, setRenamingId, onClose, onCollapse }) {
  const [searching, setSearching] = useState(false);
  const [query, setQuery] = useState('');
  const visible = useMemo(() => {
    const needle = query.trim().toLowerCase();
    return needle ? chats.filter((chat) => chat.title.toLowerCase().includes(needle)) : chats;
  }, [chats, query]);

  return (
    <div className="flex h-full flex-col">
      <div className="flex items-center justify-between px-3 pt-3 pb-1">
        <span className="px-2 text-[13px] font-semibold text-forest">DineAI Assistant</span>
        <button type="button" onClick={onClose} aria-label="Close chat list" title="Close" className="rounded-lg p-2 text-muted hover:bg-mint/70 hover:text-ink lg:hidden">
          <XIcon size={16} />
        </button>
        <button type="button" onClick={onCollapse} aria-label="Hide sidebar" title="Hide sidebar" className="hidden rounded-lg p-2 text-muted hover:bg-mint/70 hover:text-ink lg:block">
          <SidebarIcon size={18} />
        </button>
      </div>

      <nav className="space-y-0.5 px-2 py-2" aria-label="Chat actions">
        <SidebarButton icon={<NewChatIcon size={17} />} onClick={onNew} disabled={busy}>
          New chat
        </SidebarButton>
        <SidebarButton
          icon={<SearchIcon size={17} />}
          active={searching}
          onClick={() => {
            setSearching((value) => !value);
            setQuery('');
          }}
        >
          Search chats
        </SidebarButton>
      </nav>

      {searching && (
        <div className="px-3 pb-2">
          <input
            autoFocus
            value={query}
            onChange={(event) => setQuery(event.target.value)}
            onKeyDown={(event) => {
              if (event.key === 'Escape') {
                setSearching(false);
                setQuery('');
              }
            }}
            placeholder="Search your chats"
            aria-label="Search your chats"
            className="w-full rounded-xl border border-line bg-white px-3 py-2 text-[14px] placeholder:text-muted focus:border-sage focus:outline-none"
          />
        </div>
      )}

      <div className="relative min-h-0 flex-1 overflow-y-auto px-2 pb-3">
        <p className="px-3 pt-3 pb-1.5 text-[13px] text-muted">Recents</p>
        {visible.length === 0 ? (
          <p className="px-3 text-[13px] text-muted">{query ? 'No chats match your search.' : 'Your conversations will appear here.'}</p>
        ) : (
          <ul className="space-y-0.5">
            {visible.map((chat) => {
              const isActive = chat.id === activeId;
              return (
                <li key={chat.id} className={cn('group relative flex items-center rounded-xl', isActive ? 'bg-mint' : 'hover:bg-mint/60')}>
                  {renamingId === chat.id ? (
                    <RenameInput
                      initial={chat.title}
                      className="m-0.5 flex-1"
                      onDone={(title) => {
                        if (title) onRename(chat.id, title);
                        setRenamingId(null);
                      }}
                    />
                  ) : (
                    <>
                      <button
                        type="button"
                        onClick={() => onOpen(chat.id)}
                        disabled={busy}
                        aria-current={isActive ? 'true' : undefined}
                        className={cn('min-w-0 flex-1 truncate px-3 py-2 text-left text-[14px] text-ink disabled:opacity-60', isActive && 'font-medium')}
                      >
                        {chat.title}
                      </button>
                      <span
                        className={cn(
                          'flex shrink-0 items-center pr-1 opacity-0 transition-opacity group-focus-within:opacity-100 group-hover:opacity-100 [@media(hover:none)]:opacity-100',
                          isActive && 'opacity-100',
                        )}
                      >
                        <button
                          type="button"
                          onClick={() => setRenamingId(chat.id)}
                          disabled={busy}
                          aria-label={`Rename chat “${chat.title}”`}
                          title="Rename"
                          className="rounded-lg p-1.5 text-muted hover:bg-white hover:text-ink disabled:opacity-40"
                        >
                          <PencilIcon size={13} />
                        </button>
                        <button
                          type="button"
                          onClick={() => onDelete(chat.id)}
                          disabled={busy}
                          aria-label={`Delete chat “${chat.title}”`}
                          title="Delete"
                          className="rounded-lg p-1.5 text-muted hover:bg-white hover:text-danger disabled:opacity-40"
                        >
                          <TrashIcon size={13} />
                        </button>
                      </span>
                    </>
                  )}
                </li>
              );
            })}
          </ul>
        )}
      </div>

      <div className="border-t border-line p-2">
        <Link to={PERSONALIZATION_PATH} className="flex items-center gap-3 rounded-xl px-2 py-2 transition-colors hover:bg-mint/70">
          <Avatar name={user?.name} />
          <span className="min-w-0">
            <span className="block truncate text-[14px] font-medium text-ink">{user?.name}</span>
            <span className="block text-[12px] text-muted">Food preferences</span>
          </span>
        </Link>
      </div>
    </div>
  );
}

/** The chat title with a menu to rename or delete it. */
function TitleMenu({ title, canEdit, onRename, onDelete }) {
  const [open, setOpen] = useState(false);
  const ref = useRef(null);
  const close = useCallback(() => setOpen(false), []);
  useDismiss(open, close, ref);

  if (!canEdit) return <h2 className="truncate px-2 text-[16px] font-semibold">{title}</h2>;

  return (
    <div ref={ref} className="relative min-w-0">
      <button
        type="button"
        onClick={() => setOpen((value) => !value)}
        aria-haspopup="menu"
        aria-expanded={open}
        className="flex max-w-full items-center gap-1.5 rounded-lg px-2 py-1.5 text-left hover:bg-canvas"
      >
        <h2 className="truncate text-[16px] font-semibold">{title}</h2>
        <ChevronDownIcon size={14} className="shrink-0 text-muted" />
      </button>
      {open && (
        <div role="menu" className="absolute top-full left-0 z-30 mt-1 w-48 rounded-xl border border-line bg-white p-1.5 shadow-lg">
          <button
            type="button"
            role="menuitem"
            onClick={() => {
              setOpen(false);
              onRename();
            }}
            className="flex w-full items-center gap-2.5 rounded-lg px-3 py-2 text-[14px] hover:bg-canvas"
          >
            <PencilIcon size={14} /> Rename
          </button>
          <button
            type="button"
            role="menuitem"
            onClick={() => {
              setOpen(false);
              onDelete();
            }}
            className="flex w-full items-center gap-2.5 rounded-lg px-3 py-2 text-[14px] text-danger hover:bg-danger-soft"
          >
            <TrashIcon size={14} /> Delete
          </button>
        </div>
      )}
    </div>
  );
}

/* ------------------------------------------------------------------ page */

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
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [collapsed, setCollapsed] = useState(() => readFlag(SIDEBAR_KEY));
  const [renaming, setRenaming] = useState(null); // { id, where: 'sidebar' | 'header' }
  const sendingRef = useRef(false);
  const inputRef = useRef(null);
  const endRef = useRef(null);

  const active = useMemo(() => conversations.find((c) => c.id === activeId) ?? conversations[0], [conversations, activeId]);
  const lastBot = [...active.messages].reverse().find((m) => m.from === 'bot' && !m.error);
  const offline = lastBot?.meta?.analyzer === 'rules';
  const savedChats = useMemo(() => conversations.filter((c) => c.messages.length > 0), [conversations]);
  const firstName = user?.name?.trim().split(/\s+/)[0];

  useEffect(() => {
    saveConversations(user?.id, savedChats);
  }, [savedChats, user?.id]);

  // Opening a chat (or the page) jumps straight to its latest message...
  const hasData = Boolean(data);
  useLayoutEffect(() => {
    endRef.current?.scrollIntoView({ block: 'end' });
  }, [active.id, hasData]);

  // ...and new messages scroll smoothly into view.
  useEffect(() => {
    if (active.messages.length > 0) endRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' });
  }, [active.messages.length, isSending]);

  useEffect(() => {
    // Focus the message box with a mouse/trackpad; on phones it would pop the keyboard up.
    if (window.matchMedia?.('(pointer: fine)').matches) inputRef.current?.focus();
  }, [active.id, data]);

  const updateConversation = useCallback((id, update) => {
    setConversations((current) => current.map((c) => (c.id === id ? { ...update(c), updatedAt: Date.now() } : c)).sort((a, b) => b.updatedAt - a.updatedAt));
  }, []);

  /** Sends a message; with `retry`, re-asks the last question after a failed answer. */
  const send = useCallback(
    async (text, { retry = false } = {}) => {
      const message = text.trim();
      if (!message || sendingRef.current) return;
      sendingRef.current = true;
      setIsSending(true);
      if (!retry) setDraft('');

      const conversationId = active.id;
      updateConversation(conversationId, (c) => {
        const messages = retry ? c.messages.filter((m, i) => !(m.error && i === c.messages.length - 1)) : [...c.messages, { from: 'user', text: message }];
        return { ...c, title: c.messages.length === 0 ? message.slice(0, 48) : c.title, messages: messages.slice(-MAX_MESSAGES) };
      });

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

  const retryLast = useCallback(() => {
    const lastQuestion = [...active.messages].reverse().find((m) => m.from === 'user');
    if (lastQuestion) send(lastQuestion.text, { retry: true });
  }, [active.messages, send]);

  function openConversation(id) {
    if (sendingRef.current) return;
    setActiveId(id);
    setDrawerOpen(false);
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
    setDraft('');
    setDrawerOpen(false);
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

  function renameConversation(id, title) {
    // Renaming doesn't reorder the list, so update in place.
    setConversations((current) => current.map((c) => (c.id === id ? { ...c, title } : c)));
  }

  function setCollapsedRemembered(value) {
    setCollapsed(value);
    writeFlag(SIDEBAR_KEY, value);
  }

  if (isLoading && !data) {
    return (
      <div className="p-6">
        <LoadingPanel />
      </div>
    );
  }
  if (error && !data) {
    return (
      <div className="p-6">
        <ErrorPanel error={error} />
      </div>
    );
  }
  if (!data) return null;

  const { welcome, suggestions, listed_restaurants: listedRestaurants } = data.data;
  const hasMessages = active.messages.length > 0;
  const composer = (
    <Composer
      value={draft}
      onChange={setDraft}
      onSubmit={send}
      disabled={isSending}
      suggestions={suggestions}
      inputRef={inputRef}
      placeholder={window.matchMedia?.('(max-width: 639px)').matches ? 'Ask DineAI…' : 'Ask DineAI about food, prices or places…'}
    />
  );

  return (
    // Fills the height CustomerLayout gives it; only the chat list and the messages scroll.
    <section aria-label="DineAI Assistant" className="relative flex min-h-0 flex-1 bg-white">
      {/* Sidebar: a collapsible column on large screens, a drawer on small ones. */}
      {drawerOpen && <button type="button" aria-label="Close chat list" onClick={() => setDrawerOpen(false)} className="absolute inset-0 z-20 bg-ink/25 lg:hidden" />}
      <aside
        aria-label="Your chats"
        className={cn(
          'w-68 shrink-0 border-r border-line bg-canvas',
          drawerOpen ? 'absolute inset-y-0 left-0 z-30 block shadow-xl' : 'hidden',
          !collapsed && 'lg:static lg:block lg:shadow-none',
        )}
      >
        <ChatSidebar
          user={user}
          chats={savedChats}
          activeId={active.id}
          busy={isSending}
          onNew={startNewChat}
          onOpen={openConversation}
          onDelete={deleteConversation}
          onRename={renameConversation}
          renamingId={renaming?.where === 'sidebar' ? renaming.id : null}
          setRenamingId={(id) => setRenaming(id ? { id, where: 'sidebar' } : null)}
          onClose={() => setDrawerOpen(false)}
          onCollapse={() => setCollapsedRemembered(true)}
        />
      </aside>

      <div className="flex min-w-0 flex-1 flex-col">
        <header className="flex h-14 shrink-0 items-center gap-1 px-2 sm:px-4">
          <button
            type="button"
            onClick={() => setDrawerOpen(true)}
            aria-label="Open chat list"
            title="Chats"
            className="rounded-lg p-2 text-muted hover:bg-canvas hover:text-ink lg:hidden"
          >
            <SidebarIcon size={18} />
          </button>
          {collapsed && (
            <button
              type="button"
              onClick={() => setCollapsedRemembered(false)}
              aria-label="Show sidebar"
              title="Show sidebar"
              className="hidden rounded-lg p-2 text-muted hover:bg-canvas hover:text-ink lg:block"
            >
              <SidebarIcon size={18} />
            </button>
          )}
          <button
            type="button"
            onClick={startNewChat}
            disabled={isSending}
            aria-label="New chat"
            title="New chat"
            className={cn('rounded-lg p-2 text-muted hover:bg-canvas hover:text-ink disabled:opacity-50', !collapsed && 'lg:hidden')}
          >
            <NewChatIcon size={18} />
          </button>

          <div className="min-w-0 flex-1">
            {renaming?.where === 'header' && renaming.id === active.id ? (
              <RenameInput
                initial={active.title}
                className="w-full max-w-105"
                onDone={(title) => {
                  if (title) renameConversation(active.id, title);
                  setRenaming(null);
                }}
              />
            ) : (
              <TitleMenu
                title={hasMessages ? active.title : 'DineAI Assistant'}
                canEdit={hasMessages}
                onRename={() => setRenaming({ id: active.id, where: 'header' })}
                onDelete={() => deleteConversation(active.id)}
              />
            )}
          </div>

          <span
            className="hidden shrink-0 items-center gap-1.5 rounded-full border border-line px-3 py-1 text-[12px] text-muted sm:flex"
            title="Restaurants, dishes, prices and hours come only from live DineAI listings."
          >
            <span className="size-1.5 rounded-full bg-forest" aria-hidden="true" />
            Live · {listedRestaurants} restaurants
          </span>
        </header>

        {offline && (
          <p className="mx-auto mb-1 w-full max-w-3xl px-4 text-center text-[12px] text-muted sm:px-6" role="note">
            The AI model is offline, so DineAI is using basic keyword understanding. Results still come from live listings.
          </p>
        )}

        <div className="relative min-h-0 flex-1 overflow-y-auto" aria-live="polite">
          {hasMessages ? (
            <div className="mx-auto w-full max-w-3xl space-y-8 px-4 pt-4 pb-8 sm:px-6">
              {active.messages.map((message, index) => (
                <Message
                  key={index}
                  message={message}
                  isLast={index === active.messages.length - 1}
                  disabled={isSending}
                  onSuggestion={send}
                  onRetry={retryLast}
                />
              ))}
              {isSending && <TypingIndicator />}
              <div ref={endRef} />
            </div>
          ) : (
            <EmptyState name={firstName} welcome={welcome} suggestions={suggestions} onPick={send} composer={composer} />
          )}
        </div>

        {hasMessages && (
          <div className="shrink-0 bg-white px-3 pt-1 pb-3 sm:px-6">
            <div className="mx-auto max-w-3xl">
              {composer}
              <p className="mt-2 text-center text-[11px] text-muted sm:text-[12px]">{DISCLAIMER}</p>
            </div>
          </div>
        )}
      </div>
    </section>
  );
}
