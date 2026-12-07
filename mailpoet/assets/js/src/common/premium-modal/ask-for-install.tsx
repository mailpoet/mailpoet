import {
  EventHandler,
  FocusEvent,
  KeyboardEvent,
  MouseEvent,
  useEffect,
  useId,
  useRef,
  useState,
} from 'react';
import { Button } from '@wordpress/components';
import { MailPoet } from 'mailpoet';
import { PremiumAskAction } from './upgrade-info';
import { getAskCopy } from './download-copy';

type Props = {
  who: PremiumAskAction['who'];
  reason?: PremiumAskAction['reason'];
  onRequestClose: EventHandler<KeyboardEvent | MouseEvent | FocusEvent>;
  freeVersion?: string;
};

const copiedLabelMs = 2000;

export function PremiumAskForInstall({
  who,
  reason = 'install',
  onRequestClose,
  freeVersion = MailPoet.version,
}: Props): JSX.Element {
  const copy = getAskCopy(who, freeVersion, reason);
  const [copied, setCopied] = useState(false);
  const textareaRef = useRef<HTMLTextAreaElement>(null);
  const resetTimer = useRef<ReturnType<typeof setTimeout>>();

  const isMounted = useRef(true);
  const id = useId();
  const messageId = `${id}-message`;
  const helpId = `${id}-help`;

  useEffect(() => {
    isMounted.current = true;
    return () => {
      isMounted.current = false;
      clearTimeout(resetTimer.current);
    };
  }, []);

  const copyMessage = async () => {
    try {
      await navigator.clipboard.writeText(textareaRef.current.value);
    } catch (error) {
      textareaRef.current?.focus();
      textareaRef.current?.select();
      return;
    }
    if (!isMounted.current) {
      return;
    }
    setCopied(true);
    clearTimeout(resetTimer.current);
    resetTimer.current = setTimeout(() => setCopied(false), copiedLabelMs);
  };

  return (
    <div className="mailpoet-premium-ask">
      <label className="mailpoet-premium-ask__label" htmlFor={messageId}>
        {copy.label}
      </label>
      <textarea
        id={messageId}
        className="mailpoet-premium-ask__message"
        ref={textareaRef}
        rows={5}
        defaultValue={copy.message}
        aria-describedby={helpId}
      />
      <p id={helpId} className="mailpoet-premium-ask__help">
        {copy.help}
      </p>
      <span className="screen-reader-text" role="status" aria-live="polite">
        {copied ? copy.copied : ''}
      </span>
      <div className="mailpoet-premium-modal-footer">
        <Button variant="secondary" onClick={onRequestClose}>
          {copy.close}
        </Button>
        <Button variant="primary" onClick={copyMessage}>
          {copied ? copy.copied : copy.copy}
        </Button>
      </div>
    </div>
  );
}
