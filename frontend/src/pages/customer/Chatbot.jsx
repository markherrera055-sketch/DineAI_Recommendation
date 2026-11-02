import { useRef, useState } from 'react';
import { Link } from 'react-router';
import Badge, { SampleTag } from '../../components/ui/Badge';
import Button from '../../components/ui/Button';
import { ArrowUpIcon, ArrowUpRightIcon, SparkleIcon } from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { useNotice } from '../../context/NoticeContext';
import { useSampleData } from '../../hooks/useSampleData';
import { cn } from '../../lib/cn';

function RecommendationRow({ item }) {
  return (
    <div className="flex flex-col gap-4 rounded-xl border border-line p-[15px] sm:flex-row sm:items-center sm:gap-[18px] xl:mr-[48px]">
      <div className="flex items-center gap-[18px]">
        <span className="flex size-[78px] shrink-0 items-center justify-center rounded-lg bg-tangerine text-[34px]" aria-hidden="true">
          {item.emoji}
        </span>
        <div>
          <h3 className="text-lg font-bold tracking-tight sm:text-xl">{item.name}</h3>
          <p className="mt-0.5 text-[15px] text-muted">
            {item.location} • {item.cuisine} • {item.price_range}
          </p>
          <Badge className="mt-2">{item.match}% match</Badge>
        </div>
      </div>
      <Button as={Link} to={`/restaurants/${item.restaurant_id}`} className="sm:mt-auto sm:ml-auto sm:px-[14px]">
        View restaurant
      </Button>
    </div>
  );
}

function Message({ message }) {
  const fromUser = message.from === 'user';

  return (
    <div className={cn('flex flex-col', fromUser && 'items-end')}>
      <div
        className={cn(
          'w-full rounded-xl bg-mint px-5 text-[15px] leading-snug',
          fromUser ? 'max-w-[520px] pt-[18px] pb-[30px] sm:mr-[22px]' : 'max-w-[590px] py-[22px]',
          !fromUser && !message.chips && 'max-w-[560px]',
        )}
      >
        <span className="sr-only">{fromUser ? 'You said: ' : 'DineAI said: '}</span>
        {message.text}
        {message.chips && (
          <ul className="mt-[30px] flex flex-wrap gap-x-[40px] gap-y-2 pl-2.5 text-[13px] font-semibold text-forest">
            {message.chips.map((chip) => (
              <li key={chip}>{chip}</li>
            ))}
          </ul>
        )}
      </div>
      {message.recommendation && (
        <div className="mt-[26px] w-full">
          <RecommendationRow item={message.recommendation} />
        </div>
      )}
    </div>
  );
}

export default function Chatbot() {
  const { notifyPreview } = useNotice();
  const { data, error, isLoading } = useSampleData('/api/customer/chatbot');
  const [draft, setDraft] = useState('');
  const inputRef = useRef(null);

  function handleSend(event) {
    event.preventDefault();
    notifyPreview('Chatting with the DineAI assistant');
  }

  function applySuggestion(prompt) {
    setDraft(prompt);
    inputRef.current?.focus();
  }

  return (
    <>
      <PageHeader title="Your food assistant" subtitle="Tell DineAI what you feel like eating." />

      {isLoading && <LoadingPanel />}
      {error && <ErrorPanel error={error} />}

      {data && (
        <div className="mt-7 grid gap-8 lg:grid-cols-[minmax(0,1fr)_360px] xl:grid-cols-[minmax(0,1fr)_410px]">
          <section aria-label="DineAI Assistant conversation" className="flex flex-col rounded-2xl border border-line bg-white">
            <header className="-mx-px -mt-px flex items-center justify-between gap-4 rounded-2xl bg-forest px-6 py-[18px] text-white">
              <div>
                <h2 className="flex items-center gap-2.5 text-xl font-semibold">
                  <SparkleIcon size={18} />
                  DineAI Assistant
                </h2>
                <p className="mt-1 text-[13px] text-white/85">Recommendations from restaurant and menu data</p>
              </div>
              <Badge tone="lime" className="shrink-0 px-3 lg:mr-3" title="This assistant is a static preview, not a live AI.">
                Preview
              </Badge>
            </header>

            <div className="space-y-[26px] px-4 pt-6 sm:px-[26px] sm:pt-[34px]">
              <SampleTag label="Sample conversation" />
              {data.messages.map((message, index) => (
                <Message key={index} message={message} />
              ))}
            </div>

            <form onSubmit={handleSend} className="mt-auto flex flex-col gap-3 px-4 pt-12 pb-6 sm:flex-row sm:items-center sm:gap-4 sm:px-[26px] sm:pt-[72px] sm:pb-[30px]">
              <input
                ref={inputRef}
                value={draft}
                onChange={(event) => setDraft(event.target.value)}
                placeholder="Ask about dishes, price, or location..."
                aria-label="Message DineAI"
                className="h-[54px] min-w-0 flex-1 rounded-lg border border-line px-5 text-[15px] placeholder:text-muted focus:border-forest focus:ring-2 focus:ring-forest/15 focus:outline-none"
              />
              <Button type="submit" className="sm:mr-[16px] sm:w-[108px]">
                Send <ArrowUpIcon size={13} />
              </Button>
            </form>
          </section>

          <aside className="flex flex-col rounded-2xl border border-line bg-white p-[26px]">
            <h2 className="text-[26px] font-bold tracking-tight">Try asking</h2>
            <p className="mt-2 text-[15px] text-muted">Describe your preferences naturally.</p>

            <ul className="mt-8 space-y-6 lg:mt-[46px]">
              {data.suggestions.map((suggestion) => (
                <li key={suggestion.title}>
                  <button
                    type="button"
                    onClick={() => applySuggestion(suggestion.prompt)}
                    className="relative flex min-h-[96px] w-full flex-col rounded-xl border border-line px-[18px] pt-4 pb-4 text-left transition-colors hover:border-sage hover:bg-canvas"
                  >
                    <span className="pr-8 text-base font-semibold">{suggestion.title}</span>
                    <span className="mt-3 text-sm text-muted">{suggestion.prompt}</span>
                    <ArrowUpRightIcon size={15} className="absolute top-5 right-5 text-forest" />
                  </button>
                </li>
              ))}
            </ul>

            <div className="mt-10 rounded-xl bg-mint px-[18px] py-3">
              <p className="text-[15px] font-semibold text-forest">AI note</p>
              <p className="mt-1.5 text-xs leading-snug text-muted">
                Missing details are not guessed; results use available DineAI data. This assistant is a static preview in the prototype.
              </p>
            </div>
          </aside>
        </div>
      )}
    </>
  );
}
