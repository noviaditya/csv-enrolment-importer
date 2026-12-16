import { useReducer } from 'react';
import { PreviewStep } from './components/PreviewStep';
import { ResultStep } from './components/ResultStep';
import { UploadStep } from './components/UploadStep';
import { initialState, reducer } from './state/importMachine';

export function App() {
  const [state, dispatch] = useReducer(reducer, initialState);

  return (
    <main>
      <h1>enrolment-sync</h1>
      {state.kind === 'previewing' || state.kind === 'applying' ? (
        <PreviewStep state={state} dispatch={dispatch} />
      ) : state.kind === 'done' ? (
        <ResultStep preview={state.preview} result={state.result} dispatch={dispatch} />
      ) : (
        <UploadStep
          state={state}
          onStart={(fileName) => dispatch({ type: 'UPLOAD_START', fileName })}
          onOk={(preview) => dispatch({ type: 'UPLOAD_OK', preview })}
          onFail={(error) => dispatch({ type: 'UPLOAD_FAIL', error })}
          onReset={() => dispatch({ type: 'RESET' })}
        />
      )}
    </main>
  );
}
