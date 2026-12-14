import { MailPoetDate } from '../../date';

type Props = {
  date: string;
};

export function ListingDate({ date }: Props) {
  return (
    <span className="mailpoet-nowrap" title={MailPoetDate.full(date)}>
      {MailPoetDate.compact(date)}
    </span>
  );
}

ListingDate.displayName = 'ListingDate';
