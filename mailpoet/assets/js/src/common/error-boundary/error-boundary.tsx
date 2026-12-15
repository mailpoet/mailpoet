import { Component, Children, ReactNode } from 'react';
import { getComponentDisplayName } from './utils';
import { saveScreenError } from './screen-errors';

type ErrorBoundaryState = {
  hasError: boolean;
  error?: string;
};

export type ErrorBoundaryProps = {
  onError?: (state: ErrorBoundaryState) => ReactNode;
  children?: ReactNode;
};

export class ErrorBoundary extends Component<
  ErrorBoundaryProps,
  ErrorBoundaryState
> {
  constructor(props: ErrorBoundaryProps) {
    super(props);
    this.state = {
      hasError: false,
      error: '',
    };
  }

  static getDerivedStateFromError(error: Error & { fileName?: string }) {
    return {
      hasError: true,
      error: `${error?.toString()} \nFile name: ${
        error?.fileName ?? 'No fileName reported'
      } \nStack trace: ${error?.stack ?? 'No stack trace reported'}`,
    };
  }

  componentDidCatch() {
    // getDerivedStateFromError has already put the error details into the state
    saveScreenError(this.state.error ?? '');
  }

  render() {
    const { onError } = this.props;
    const { hasError, error } = this.state;
    if (hasError) {
      if (onError) {
        return onError(this.state);
      }
      return (
        <>
          <h1>
            The application{' '}
            <strong>
              {Children.map(this.props.children, (child) =>
                getComponentDisplayName(child),
              ).join(', ')}{' '}
            </strong>
            encountered an error
          </h1>
          <p>
            Please report the following error to{' '}
            <a href="https://www.mailpoet.com/support/">MailPoet support</a>
          </p>
          <pre>{error}</pre>
        </>
      );
    }
    return this.props.children;
  }
}
