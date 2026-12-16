import { formatNz } from '../format';

interface Props {
  iso: string;
}

/** Pacific/Auckland display with the raw ISO UTC value in the hover title. */
export function Timestamp({ iso }: Props) {
  return (
    <time dateTime={iso} title={iso}>
      {formatNz(iso)}
    </time>
  );
}
