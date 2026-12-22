import { PrivacyCentre } from '../components/widgets';

export default function Privacy() {
  // <sahmati-privacy-centre>: consents, consent history and rights requests, from /api/privacy.
  return (
    <>
      <h1>Privacy centre</h1>
      <PrivacyCentre api="/api/privacy" />
    </>
  );
}
