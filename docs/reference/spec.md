# Spec and conformance

Sahmati is defined by a language-neutral spec, so every package behaves the same way. The Laravel and Node.js packages both pass the same conformance cases on every change.

<!--@include: ../../spec/README.md{3,}-->

## Conformance cases

The cases in [`spec/conformance`](https://github.com/harishprp370/sahmati/tree/main/spec/conformance) are JSON: a starting config, a list of steps (grant, withdraw, open a request, advance the clock...) and what must be true afterwards. Each package runs them all in its test suite.

## Writing a port

Want Sahmati in Django, Rails, Go or Spring? Implement the spec, run the conformance cases, and open an issue to talk it through. See [CONTRIBUTING.md](https://github.com/harishprp370/sahmati/blob/main/CONTRIBUTING.md).
