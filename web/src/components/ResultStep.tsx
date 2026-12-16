import type { ApplyResult, PreviewMeta } from '../api/types';
import { rejectsUrl } from '../api/client';
import { rejectCount } from '../summary';
import type { WizardAction } from '../state/importMachine';

interface Props {
  preview: PreviewMeta;
  result: ApplyResult;
  dispatch: (action: WizardAction) => void;
}

export function ResultStep({ preview, result, dispatch }: Props) {
  const applied = result.applied;
  const rejectable = rejectCount(preview.summary);

  return (
    <section className="result-step">
      <h2>Import complete</h2>
      <dl>
        <dt>create</dt>
        <dd>{applied.create}</dd>
        <dt>update</dt>
        <dd>{applied.update}</dd>
        <dt>unchanged</dt>
        <dd>{applied.unchanged}</dd>
        <dt>skipped</dt>
        <dd>{applied.skipped}</dd>
        <dt>conflict</dt>
        <dd>{applied.conflict}</dd>
        <dt>Duration</dt>
        <dd>{result.duration_ms} ms</dd>
        <dt>Run ID</dt>
        <dd>{result.run_id}</dd>
      </dl>

      {result.drift && (
        <p role="status" className="alert">
          The database changed between preview and apply, so the applied counts can differ from the
          preview.
        </p>
      )}

      <div className="actions">
        {rejectable > 0 ? (
          <a href={rejectsUrl(preview.id)} download>
            Download rejects.csv
          </a>
        ) : (
          <button type="button" disabled>
            Download rejects.csv
          </button>
        )}
        <button type="button" onClick={() => dispatch({ type: 'RESET' })}>
          Import Another File
        </button>
      </div>
    </section>
  );
}
