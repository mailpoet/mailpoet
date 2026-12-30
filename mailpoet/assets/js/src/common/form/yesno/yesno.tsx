import classnames from 'classnames';
import { RadioGroupControl } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

type Props = {
  label: string;
  name: string;
  checked?: boolean;
  onCheck: (isChecked: boolean) => void;
  showError?: boolean;
  disabled?: boolean;
  automationId?: string;
};

const getValue = (checked?: boolean): string => {
  if (checked === true) return 'yes';
  if (checked === false) return 'no';
  return '';
};

export function YesNo({
  label,
  name,
  checked,
  onCheck,
  showError,
  disabled,
  automationId,
}: Props) {
  return (
    <div
      className={classnames({
        'mailpoet-form-yesno': true,
        'mailpoet-form-yesno-error': showError,
      })}
      data-automation-id={automationId}
    >
      <RadioGroupControl
        label={label}
        hideLabelFromVision
        name={name}
        disabled={disabled}
        aria-invalid={showError}
        value={getValue(checked)}
        items={[
          { label: __('Yes', 'mailpoet'), value: 'yes' },
          { label: __('No', 'mailpoet'), value: 'no' },
        ]}
        onValueChange={(value) => onCheck(value === 'yes')}
      />
    </div>
  );
}
