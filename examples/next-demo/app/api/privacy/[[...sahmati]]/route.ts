import { createRouteHandlers } from '@sahmati/next';
import { principalFromRequest } from '@/lib/auth';
import { getSahmati } from '@/lib/sahmati';

// Database drivers need the Node.js runtime, not Edge.
export const runtime = 'nodejs';
export const dynamic = 'force-dynamic';

// The JSON API from spec/http.md at /api/privacy/*, used by @sahmati/widgets.
export const { GET, POST } = createRouteHandlers(getSahmati, {
  principal: principalFromRequest,
  bannerPurposes: ['analytics'],
  consentPurposes: ['marketing', 'analytics'],
});
