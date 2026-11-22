import { Component } from 'react';
import Button from './Button';

/** A page's code file is gone (usually a new version was deployed while the tab was open). */
function isChunkLoadError(error) {
  return /Failed to fetch dynamically imported module|Importing a module script failed|error loading dynamically imported module/i.test(String(error?.message ?? error));
}

/**
 * Catches errors thrown while rendering a page, so one broken screen shows a recovery
 * message instead of a blank app. `resetKey` (the current path) clears the error when the
 * user navigates elsewhere.
 */
export default class ErrorBoundary extends Component {
  constructor(props) {
    super(props);
    this.state = { error: null, resetKey: props.resetKey };
  }

  static getDerivedStateFromError(error) {
    return { error };
  }

  static getDerivedStateFromProps(props, state) {
    if (props.resetKey !== state.resetKey) {
      return { error: null, resetKey: props.resetKey };
    }
    return null;
  }

  componentDidCatch(error, info) {
    console.error('DineAI page error', error, info?.componentStack);
  }

  render() {
    const { error } = this.state;

    if (!error) return this.props.children;

    const outdated = isChunkLoadError(error);

    return (
      <div role="alert" className="flex min-h-[60vh] items-center justify-center px-6 py-16">
        <div className="max-w-md rounded-2xl border border-line bg-white px-6 py-10 text-center">
          <h1 className="text-xl font-bold">{outdated ? 'DineAI has been updated' : 'Something went wrong on this page'}</h1>
          <p className="mt-2 text-sm text-muted">
            {outdated
              ? 'A newer version is available. Reload to continue; nothing you saved is lost.'
              : 'This screen hit an unexpected problem. Your data is safe. Try again, or go back to the home page.'}
          </p>
          <div className="mt-6 flex flex-wrap justify-center gap-2">
            {!outdated && (
              <Button variant="outline" onClick={() => this.setState({ error: null })}>
                Try again
              </Button>
            )}
            <Button onClick={() => window.location.reload()}>Reload</Button>
            {!outdated && (
              <Button variant="ghost" onClick={() => window.location.assign('/')}>
                Home
              </Button>
            )}
          </div>
        </div>
      </div>
    );
  }
}
