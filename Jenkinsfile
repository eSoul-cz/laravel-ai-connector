@Library(['testing', 'dockerHelpers', 'pipelines']) _

// eSoul's shared `templateAddonPipeline` step (library `pipelines`) for an external template addon that also carries a Composer package
// (ADR-0001 of this repository, Decision 7). It runs the package checks (composer validate, PHPStan, code style, PHPUnit with Testbench, on the
// PHP versions of the package matrix), then clones eSoul-cz/app-templates `main` and, for every variant that `addon.json` declares, builds it
// with this addon (`bin/templates build <variant> --addon=<this checkout>`) and runs the variant's own checks. It runs on every push and
// nightly, so a change in app-templates that breaks the addon shows up within a day.
templateAddonPipeline(package: true, nightly: true)
