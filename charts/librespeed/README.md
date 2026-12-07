# LibreSpeed Helm chart

See the [project README](https://github.com/librespeed/speedtest#kubernetes) for installation on Kubernetes 1.28 or newer.

## Overrides

Save overrides in a values file and pass it to the install command with `-f my-values.yaml`. The chart uses the [bjw-s app-template values structure](https://bjw-s-labs.github.io/helm-charts/docs/app-template/) under the `app-template` key. The default image is `ghcr.io/librespeed/speedtest:6.3.2`, and the default chart leaves resource requests and limits unset.

```yaml
app-template:
  controllers:
    librespeed:
      containers:
        app:
          image:
            repository: ghcr.io/librespeed/speedtest
            tag: "6.3.2-alpine"
          resources:
            requests:
              cpu: 100m
              memory: 64Mi
            limits:
              memory: 256Mi
```

## Releasing

Publish the chart's default image through the Docker workflow before releasing the chart. Push a tag matching the version in `Chart.yaml`, such as `helm-v0.1.0`. The Helm workflow installs and smoke-tests the packaged chart in kind before pushing it to GHCR.

After the first push, a package administrator must set the visibility of the `charts/librespeed` package to **Public** in GitHub's package settings. [GitHub package visibility](https://docs.github.com/en/packages/learn-github-packages/configuring-a-packages-access-control-and-visibility#configuring-visibility-of-a-package)

From the repository root, verify anonymous access and repeat the smoke test against the OCI reference in a fresh disposable cluster.

```sh
(
  set -eu
  scratch=$(mktemp -d)
  trap 'rm -r "$scratch"' EXIT
  export HELM_REGISTRY_CONFIG="$scratch/registry.json"
  export DOCKER_CONFIG="$scratch"
  chart=oci://ghcr.io/librespeed/charts/librespeed
  helm pull "$chart" --version 0.1.0 --destination "$scratch"
  bash charts/librespeed/tests/smoke.sh "$chart" --version 0.1.0
)
```
