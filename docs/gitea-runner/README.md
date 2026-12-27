# Gitea Actions runner (self-hosted)

How the CI runner for this repo is set up, and why.

| File | Purpose |
|---|---|
| `truenas-app.yaml` | The TrueNAS SCALE app definition (Install via YAML). |
| `config.yaml` | Hardened runner settings, stored in the runner's volume as `/data/config.yaml`. |

## Security model
- Registered on the **repository**, not instance-wide: it only runs this repo's workflows.
- The runner container holds the Docker socket (it must, to start job containers). That is
  root-equivalent on the host, so only trusted repos/pushers may use it.
- **Jobs never get the Docker socket** (`docker_host: "-"`), never run privileged, and cannot mount
  host paths (`valid_volumes: []`). Each job gets its own network with only its service containers.
- Runner image and workflow actions are pinned (digest / commit SHA). See `CLAUDE.md`.

## Install / update the config
In the host shell (TrueNAS: System -> Shell):
```bash
RUNNER=$(docker ps --filter name=gitea-runner --format '{{.Names}}' | head -1)
docker exec -i "$RUNNER" sh -c 'cat > /data/config.yaml' < config.yaml   # or paste via heredoc
docker restart "$RUNNER"
```
Then check the app log for `declare successfully`, and re-run a workflow: in the job log, service
containers must show `Binds:[]` (no `/var/run/docker.sock`).

## Troubleshooting
- `runs.using ... got node24`: runner too old; use act_runner >= 0.6.
- Jobs cannot reach Gitea: `GITEA_INSTANCE_URL` must not be `localhost` (jobs run in their own containers).
- Lost `/data`: delete the runner in Gitea, create a new token, start the app again.
