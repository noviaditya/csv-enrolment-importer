import { useEffect, useRef, useState } from 'react';
import { createPreview, isAbort } from '../api/client';
import { formatBytes } from '../format';
import type { PreviewMeta } from '../api/types';
import type { ErrorCause } from '../state/importMachine';

interface Props {
  state:
    | { kind: 'idle' }
    | { kind: 'uploading'; fileName: string }
    | { kind: 'error'; cause: ErrorCause; detail: string };
  onStart: (fileName: string) => void;
  onOk: (preview: PreviewMeta) => void;
  onFail: (error: unknown) => void;
  onReset: () => void;
}

const ERROR_HEADING: Record<ErrorCause, string> = {
  file: 'The file could not be used',
  expired: 'Preview expired',
  unexpected: 'Upload failed',
};

export function UploadStep({ state, onStart, onOk, onFail, onReset }: Props) {
  const [file, setFile] = useState<File | null>(null);
  const [emptyAlert, setEmptyAlert] = useState(false);
  const controllerRef = useRef<AbortController | null>(null);

  useEffect(() => {
    return () => controllerRef.current?.abort();
  }, []);

  if (state.kind === 'uploading') {
    return (
      <section aria-live="polite" className="progress">
        <p>Uploading &amp; analyzing CSV...</p>
        <p className="muted">{state.fileName}</p>
        <button
          type="button"
          onClick={() => {
            controllerRef.current?.abort();
            onReset();
          }}
        >
          Cancel
        </button>
      </section>
    );
  }

  if (state.kind === 'error') {
    return (
      <section className="error-panel" role="alert">
        <h2>{ERROR_HEADING[state.cause]}</h2>
        {state.cause === 'expired' ? (
          <>
            <p>This preview has expired. Upload the CSV again to continue.</p>
            <button type="button" onClick={onReset}>
              Upload again
            </button>
          </>
        ) : (
          <>
            <p>{state.detail}</p>
            <button
              type="button"
              onClick={() => {
                setFile(null);
                onReset();
              }}
            >
              Choose another file
            </button>
          </>
        )}
      </section>
    );
  }

  const submit = async () => {
    if (file === null) return;
    if (file.size === 0) {
      setEmptyAlert(true);
      return;
    }
    setEmptyAlert(false);
    onStart(file.name);
    const controller = new AbortController();
    controllerRef.current = controller;
    try {
      onOk(await createPreview(file, controller.signal));
    } catch (error) {
      if (isAbort(error)) {
        onReset();
      } else {
        onFail(error);
      }
    } finally {
      controllerRef.current = null;
    }
  };

  return (
    <section className="upload-step">
      <h2>Upload a CSV</h2>
      <form
        onSubmit={(event) => {
          event.preventDefault();
          void submit();
        }}
      >
        <label htmlFor="csv-file">CSV file</label>
        <input
          id="csv-file"
          type="file"
          accept=".csv"
          onChange={(event) => {
            setFile(event.target.files?.[0] ?? null);
            setEmptyAlert(false);
          }}
        />
        {file !== null && (
          <p className="file-info">
            {file.name} ({formatBytes(file.size)})
          </p>
        )}
        {emptyAlert && <p role="alert">The selected file is empty. Choose a file with data.</p>}
        <button type="submit" disabled={file === null}>
          Upload and preview
        </button>
      </form>
    </section>
  );
}
