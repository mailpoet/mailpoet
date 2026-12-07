import { createReduxStore, register } from '@wordpress/data';
import type { RecipientType } from '../shared/recipient-type';

export const STORE_NAME = 'mailpoet/email-editor';

type State = {
  sendPanel: {
    isOpen: boolean;
  };
  // The recipient type the merchant picked, shared by the sidebar and the
  // send panel. Null until they pick one.
  chosenRecipientType: RecipientType | null;
};

const DEFAULT_STATE: State = {
  sendPanel: {
    isOpen: false,
  },
  chosenRecipientType: null,
};

const actions = {
  openSendPanel: () => ({ type: 'OPEN_SEND_PANEL' as const }),
  closeSendPanel: () => ({ type: 'CLOSE_SEND_PANEL' as const }),
  toggleSendPanel: () => ({ type: 'TOGGLE_SEND_PANEL' as const }),
  setChosenRecipientType: (recipientType: RecipientType) => ({
    type: 'SET_CHOSEN_RECIPIENT_TYPE' as const,
    recipientType,
  }),
};

type Action = ReturnType<typeof actions[keyof typeof actions]>;

function reducer(state: State | undefined, action: Action): State {
  const currentState = state ?? DEFAULT_STATE;
  switch (action.type) {
    case 'OPEN_SEND_PANEL':
      return { ...currentState, sendPanel: { isOpen: true } };
    case 'CLOSE_SEND_PANEL':
      return { ...currentState, sendPanel: { isOpen: false } };
    case 'TOGGLE_SEND_PANEL':
      return {
        ...currentState,
        sendPanel: { isOpen: !currentState.sendPanel.isOpen },
      };
    case 'SET_CHOSEN_RECIPIENT_TYPE':
      return { ...currentState, chosenRecipientType: action.recipientType };
    default:
      return currentState;
  }
}

const selectors = {
  isSendPanelOpen: (state: State) => state.sendPanel.isOpen,
  getChosenRecipientType: (state: State) => state.chosenRecipientType,
};

export const store = createReduxStore(STORE_NAME, {
  reducer,
  actions,
  selectors,
});

register(store);
