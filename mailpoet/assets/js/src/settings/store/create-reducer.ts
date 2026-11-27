import { setWith, clone, get, isEqual } from 'lodash';
import {
  State,
  Action,
  KeyActivationState,
  MssStatus,
  PremiumStatus,
  TestEmailState,
} from './types';
import { normalizeSettings } from './normalize-settings';

export function createReducer(defaultValue: State) {
  let keyActivation: KeyActivationState;
  return (
    state: State = defaultValue, // eslint-disable-line @typescript-eslint/default-param-last
    action: Action,
  ): State => {
    switch (action.type) {
      case 'SET_SETTING': {
        const newState = setWith(
          clone(state),
          ['data', ...action.path],
          action.value,
          clone,
        );

        newState.save.hasUnsavedChanges = !isEqual(
          newState.data,
          state.originalData,
        );

        return newState;
      }
      case 'SET_SETTINGS': {
        const newState = {
          ...state,
          data: normalizeSettings(action.value as Record<string, unknown>),
        };

        newState.save.hasUnsavedChanges = !isEqual(
          newState.data,
          state.originalData,
        );

        return newState;
      }
      case 'SET_ERROR_FLAG': {
        // Every card stays mounted on the one-page settings, so each setting
        // reports its error under its own name and one valid setting can't
        // clear an error another one reported.
        const errorSources = {
          ...state.flags.errorSources,
          [action.source]: !!action.value,
        };
        return {
          ...state,
          flags: {
            ...state.flags,
            errorSources,
            error: Object.values(errorSources).some(Boolean),
          },
        };
      }
      case 'SAVE_STARTED':
        return {
          ...state,
          save: {
            inProgress: true,
            error: null,
            hasUnsavedChanges: state.save.hasUnsavedChanges,
          },
        };
      case 'SAVE_DONE':
        return {
          ...state,
          // Later changes compare with what was saved, not with the page load.
          originalData: state.data,
          save: { inProgress: false, error: null, hasUnsavedChanges: false },
        };
      case 'FULL_SAVE_DONE':
        return {
          ...state,
          originalData: state.data,
          save: { inProgress: false, error: null, hasUnsavedChanges: false },
        };
      case 'MARK_SETTINGS_SAVED': {
        let { originalData } = state;
        action.paths.forEach((path) => {
          originalData = setWith(
            clone(originalData),
            path,
            get(state.data, path),
            clone,
          );
        });
        return {
          ...state,
          originalData,
          save: {
            ...state.save,
            hasUnsavedChanges: !isEqual(state.data, originalData),
          },
        };
      }
      case 'PARTIAL_SAVE_DONE': {
        let { data, originalData } = state;
        action.values.forEach(({ path, value }) => {
          data = setWith(clone(data), path, value, clone);
          originalData = setWith(clone(originalData), path, value, clone);
        });
        return {
          ...state,
          data,
          originalData,
          save: {
            inProgress: false,
            error: null,
            hasUnsavedChanges: !isEqual(data, originalData),
          },
        };
      }
      case 'SAVE_FAILED':
        return {
          ...state,
          save: {
            inProgress: false,
            error: action.error,
            hasUnsavedChanges: state.save.hasUnsavedChanges,
          },
        };
      case 'SET_RE_ENGAGEMENT_NOTICE':
        return {
          ...state,
          reEngagement: {
            showNotice: action.value.showNotice,
            action: action.value.action,
          },
        };
      case 'UPDATE_KEY_ACTIVATION_STATE':
        keyActivation = { ...state.keyActivation, ...action.fields };
        keyActivation.isKeyValid = null;
        if (
          keyActivation.mssStatus !== null &&
          keyActivation.premiumStatus !== null
        ) {
          keyActivation.isKeyValid =
            keyActivation.mssStatus !== MssStatus.INVALID ||
            keyActivation.premiumStatus !== PremiumStatus.INVALID;
        }
        return { ...state, keyActivation };
      case 'START_TEST_EMAIL_SENDING':
        return {
          ...state,
          testEmail: { state: TestEmailState.SENDING, error: null },
        };
      case 'TEST_EMAIL_SUCCESS':
        return {
          ...state,
          testEmail: { state: TestEmailState.SUCCESS, error: null },
        };
      case 'TEST_EMAIL_FAILED':
        return {
          ...state,
          testEmail: { state: TestEmailState.FAILURE, error: action.error },
        };
      default:
        return state;
    }
  };
}
