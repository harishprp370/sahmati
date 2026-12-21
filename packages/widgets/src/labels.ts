// Every piece of text the widgets show. Override any of them for your wording or language:
//   el.labels = { acceptAll: 'Allow all' }

export const defaultLabels = {
  // banner
  bannerTitle: 'Your privacy choices',
  bannerIntro: 'We would like to use your data for the purposes below. You can change your mind at any time.',
  acceptAll: 'Accept all',
  rejectAll: 'Reject all',
  choose: 'Choose',
  saveChoices: 'Save choices',
  dataUsed: 'Data used',
  readNotice: 'Read the full notice',
  hideNotice: 'Hide notice',
  changeLater: 'You can change these choices later in your privacy settings.',
  // consents
  consentsTitle: 'How we use your data',
  stateGranted: 'On',
  stateDenied: 'Off (you said no)',
  stateWithdrawn: 'Off (you withdrew)',
  stateNone: 'Off (not asked yet)',
  childBlocked: 'Not available for accounts of children.',
  restricted: 'Processing is paused while your erasure request is open.',
  saved: 'Saved.',
  noPurposes: 'There is nothing to choose right now.',
  // requests
  requestsTitle: 'Your rights',
  requestsIntro: 'Ask for a copy of your data, a correction, erasure, or raise a complaint.',
  requestType: 'What would you like to do?',
  message: 'Details (optional)',
  nomineeName: 'Nominee name',
  nomineeContact: 'Nominee email or phone',
  submit: 'Send request',
  sent: 'Request sent. We will reply by',
  accessReady: 'Your data is ready. Use “Download my data” below.',
  requestDone: 'Request completed.',
  yourRequests: 'Your requests',
  noRequests: 'You have not made any requests.',
  due: 'Reply due',
  download: 'Download my data',
  'type.access': 'Get a copy of my data',
  'type.correction': 'Correct my data',
  'type.completion': 'Complete my data',
  'type.update': 'Update my data',
  'type.erasure': 'Erase my data',
  'type.grievance': 'Raise a complaint',
  'type.nomination': 'Nominate someone to act for me',
  'status.open': 'Open',
  'status.in_progress': 'In progress',
  'status.completed': 'Done',
  'status.rejected': 'Declined',
  // privacy centre
  contact: 'Questions? Contact',
  loading: 'Loading…',
  retry: 'Try again',
};

export type Labels = typeof defaultLabels;
export type LabelKey = keyof Labels;
