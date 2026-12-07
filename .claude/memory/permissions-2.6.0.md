# Permissions model for 2.6.0

Panopticon 2.6.0 replaces the six privileges described in `permissions.md` with the model below. The maintainer
decided it on 2026-12-07. Until the code is changed, `permissions.md` still describes what the code does; this file
says where it is going. Do not reopen a decision here without asking the maintainer.

**Why:** six independent flags, three of them grantable globally or through a group, plus special rules for a site's
creator, made combinations nobody could reason about. Most permission fixes made for 2.6.0 were one page, the API or a
task deciding differently from another.

**How to apply:** plan, implement, test and document the 2.6.0 permission work from this file. Once the code matches
it, fold it into `permissions.md` and delete this file.

## The model

There are two levels of access to a site: **view** and **manage**. Manage includes view. Users have no other access to
a site than what one of these sources gives them:

- **Superuser**: manages every site, and the application itself (settings, users, groups, logs, mail templates, all
  scheduled tasks, self-update).
- **Self-serve** (one user flag; it replaces Add Own and Self-Manage): may add sites, and manages the sites they created,
  except for publishing and unpublishing them.
- **Group role**: every group has one role, *none*, *viewer* or *manager*, which applies to its members on the sites
  attached to it. Managers do everything on those sites, publishing and unpublishing included: decision 3 limits
  Self-serve users only.
- **Applies to all sites**: an option of any group. Such a group counts as attached to every site, current and future,
  so its role applies everywhere (decision 5).

Access only adds up: there are no denials and no partial grants.

## Decisions and their reasons

1. **The role is stored on the group**, not on each user's membership.
   Reason: groups already carry their privileges, so the migration is straightforward: a group's three switches become
   one role. Consequence: a client's viewers and its managers are two groups, both attached to that client's sites.
   Groups with no role stay valid: they also organise sites, select email recipients and password reset users, set
   API token limits and MCP tool restrictions, and are the registration default group.
2. **Only Superusers change a site's groups or its owner**, including through Batch.
   Reason: anything else would let one manager lock other managers out of a site, very likely by accident.
   Consequence: today's global Administrators lose this when they become managers of all sites.
3. **Self-serve users may delete their own sites, but not publish or unpublish them.**
   Reason: publishing affects how much of the server's resources a site uses. A Superuser may unpublish a misbehaving
   site while investigating it with its owner, and the owner must not be able to undo that. Deleting lets an owner get
   rid of a site they no longer look after, e.g. handed over to another integrator, without involving a Superuser.
   Installations with self-serve users are assumed to mostly sell a multi-tenant, self-managed monitoring service.
4. **Creating a site gives no access to it without the Self-serve flag.**
   Reason: the intent of the old setups which allowed this is unknowable. Users with Add Own alone could add sites, but
   would reasonably have expected not to see them. After the upgrade a Superuser makes them a viewer, Self-serve, or
   puts them in a group for those sites. This ends the "creator may always see" rule of `permissions.md`.
5. **Groups can apply to all sites**, for users who manage, or view, every site without being Superusers.
   Reason: e.g. a web agency's staff who are not its owner or CTO. A manager group which applies to all sites gives
   exactly that access, without escalating them to Superuser. It is an option of any group, not one built-in group,
   because a group has one role (decision 1); built-in groups would also be special cases of their own.
6. **Viewers may reload a site's information and its extensions' information.**
   Reason: it is not a privileged operation. View-only users often know something changed on a site and need the
   monitoring to catch up.
7. **Managers cannot add sites.** Only Superusers and Self-serve users can.
   Reason: managing and adding sites are different job functions. An agency may let its clients' contact people manage
   their sites, but only let supervisors add sites, so the monitoring server is not abused.
8. **The Reports page is open to everyone who can view a site**, limited to the sites they can view.
   Reason: an agency's client, in a viewer group for their sites, gets a live picture of the work done on them without
   having to contact the agency.
9. **Site notification emails go by default to Superusers, the site's managers, and its Self-serve owner; each group
   sets whether its members receive them.**
   Reason: the default suits the most common installation, one person or a small agency monitoring their own sites. A
   self-service monitoring service wants only the owner to get them. An agency may want its clients (viewers) to get
   them, to show it is on top of things. Panopticon cannot know which, so it must offer the choice.
   Superusers belong to no group, so a global **"Superusers receive site emails"** switch, on by default, decides for
   them. Its intent, which the documentation must explain: on most installations the Superuser is the person who looks
   after the sites, and needs the emails. On a self-service monitoring service the Superuser runs the service, not the
   customers' sites, and would otherwise receive every email about every customer's site.
10. **Groups with only Execute, or only Administration, become manager groups.**
    Reason: under any reasonable reading of the old rules this setup made no sense, and it most likely meant a manager.
    2.6.0 deliberately has no role which can act on a site but not change its configuration, since that makes little
    to no sense. The documentation and the release notes must say so explicitly.
11. **Users with Edit Own but not Add Own get nothing on upgrade**; a Superuser decides.
    Reason: as in decision 4, their intent is unknowable. Making them Self-serve would quietly let them add sites, i.e.
    make the server request URLs of their choosing.
12. **Users with Administration on all sites become managers of all sites, but not Self-serve**, so they can no longer
    add sites.
    Reason: decision 7, managing and adding sites are different jobs. A Superuser gives Self-serve to those who should
    still add sites.

## Upgrade mapping

| Before                                  | After                                          |
|-----------------------------------------|------------------------------------------------|
| `super`                                 | Superuser                                      |
| `addown` and `editown`                  | Self-serve                                     |
| `addown` alone                          | nothing; a Superuser must decide (decision 4)  |
| `editown` alone                         | nothing; a Superuser must decide (decision 11) |
| global `view`                           | member of "All sites – viewers"                |
| global `run` and/or `admin`             | member of "All sites – managers" (10, 12)      |
| group with `view` only                  | viewer                                         |
| group with `run` and/or `admin`         | manager (decision 10)                          |
| group with no privileges                | role none                                      |

The upgrade creates the two "All sites" groups (viewer and manager roles, applying to all sites) only if someone needs
to be put in them. A user's privileges combine: e.g. global `view` plus `addown` and `editown` means both the viewers
group and Self-serve.

## Implementation

- One policy object answers both the PHP checks (`canView()`, `canManage()`) and the SQL scoping of site lists, reports
  and email recipients, so the two cannot drift. A test checks that they agree.
- One data-driven matrix (user level × ownership × group role × action) is the single test source of truth, and
  replaces the action table in `permissions.md`.
- The data migration runs on every upgrade route (self-update, Docker, CLI) and can run twice safely.
- Decided: **the old privilege names stop working in 2.6.0.** `User::authorise('panopticon.*', …)` with an old name,
  and `group:add --privilege`, are not kept as aliases. The documentation gets a migration note for `user_code` and
  CLI scripts, mapping each old name to its replacement. `panopticon.super` keeps its name.
- Decided: **Superusers are told whose access the upgrade changed**: a dashboard notice listing each affected user,
  what they had and what they have now, shown until dismissed, and also written to the log.
  Reason: the users who lose access are exactly the ones a Superuser must act on, and nobody reads the log unprompted.

## Documentation and release

- The public tracking issue is gh-1131. Keep it in step with decisions made later, and tick its checklist as the work
  lands. It deliberately says nothing about the permission bugs fixed for 2.6.0; keep it that way until they ship.
- Do not push the wiki (`wiki/panopticon`) until the 2.6.0 permission work is finished. Its unpushed commits describe
  the interim rules, which never ship.
- The wiki page `Permissions-in-Panopticon-2.6.0` (in `wiki/panopticon`, relative to the common projects root) explains
  these decisions to users. Keep it in step with this file. `Users-and-Groups`, `API-Tasks` and `CLI-user-and-group`
  must be rewritten for the new model.
- The interim model in the CHANGELOG's 2.6.0 section (Execute split from Administration, Edit Own renamed to
  Self-Manage, Self-Manage including View and Execute) never ships on its own. Replace those entries with ones
  describing the new model, and keep the security fixes.

Related: `permissions.md`, `task-params-authority.md`, `security-self-review.md`.
