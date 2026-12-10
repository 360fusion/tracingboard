// Removes what staging runs (staging-run.mjs) leave behind: their stamped clubs, accounts, directory lodges, halls and
// provinces, with every row that hangs off them. Only names carrying a run's stamp are matched, and a club with
// anyone but run accounts in it is never touched.
// Usage: node tests/journeys/staging-cleanup.mjs           (dry run: lists what would go, then rolls back)
//        node tests/journeys/staging-cleanup.mjs --apply   (does it, in one transaction)
// Built website versions of clubs that are gone are removed too. Not removed: uploaded files, and rows that point at them only
// by model name (media, notifications).
import { execFileSync } from 'child_process';

const APPLY = process.argv.includes('--apply');
const SSH = ['-o', 'BatchMode=yes', 'forge@167.99.193.125'];
const RUN_EMAIL = String.raw`^run-.*\.[a-z0-9]{5}@example\.com$`;
const RUN_CLUB = String.raw`^(wealden-lodge-9[0-9]{4}|lodge-of-unity-[a-z0-9]{5}|lodge-of-fraternity-[a-z0-9]{5}|(riverside|kingsgate)-masonic-hall-[a-z0-9]{5}-journey-test|province-of-journey-test-[a-z0-9]{5}(-royal-arch)?)$`;

const sql = String.raw`
\set ON_ERROR_STOP on
begin;
-- Deletes rows of tbl whose col is in ids, after first deleting (depth first) every row that would block or cascade
-- from them. Set-null keys are left to PostgreSQL.
create function pg_temp.purge(tbl regclass, col text, ids bigint[], depth int) returns void as $$
declare r record; child_ids bigint[]; n bigint; int_id bool;
begin
    if ids is null or cardinality(ids) = 0 then return; end if;
    if depth > 15 then raise exception 'too deep at %', tbl; end if;
    for r in select c.conrelid::regclass as child, a.attname as fk
             from pg_constraint c join pg_attribute a on a.attrelid = c.conrelid and a.attnum = c.conkey[1]
             where c.contype = 'f' and c.confrelid = tbl and cardinality(c.conkey) = 1 and c.confdeltype not in ('n', 'd') loop
        select exists(select 1 from pg_attribute where attrelid = r.child and attname = 'id' and not attisdropped
                      and atttypid in ('int8'::regtype, 'int4'::regtype)) into int_id;
        if int_id then
            execute format('select array_agg(id) from %s where %I = any($1)', r.child, r.fk) into child_ids using ids;
            if r.child = tbl then child_ids := array(select unnest(child_ids) except select unnest(ids)); end if;
            perform pg_temp.purge(r.child, 'id', child_ids, depth + 1);
        else
            execute format('delete from %s where %I = any($1)', r.child, r.fk) using ids;
            get diagnostics n = row_count;
            if n > 0 then raise notice 'gone % %', r.child, n; end if;
        end if;
    end loop;
    execute format('delete from %s where %I = any($1)', tbl, col) using ids;
    get diagnostics n = row_count;
    if n > 0 then raise notice 'gone % %', tbl, n; end if;
end $$ language plpgsql;

create temp table run_users as select id, email from users where email ~ '${RUN_EMAIL}';
create temp table run_clubs as select c.id, c.slug from clubs c where c.slug ~ '${RUN_CLUB}'
    and not exists (select 1 from club_user cu where cu.club_id = c.id and cu.user_id not in (select id from run_users));
create temp table run_lodges as select id, name, number from lodges
    where name ~ '^(Lodge of Unity|St Aidan''s Lodge) [a-z0-9]{5}$' or (name = 'Wealden Lodge' and number ~ '^9[0-9]{4}$');
create temp table run_halls as select id, name from masonic_halls where name ~ '^(Riverside|Kingsgate) Masonic Hall [a-z0-9]{5} \(journey test\)$';
create temp table run_provinces as select id, name from provinces where code ~ '^journey_[a-z0-9]{5}$';

select 'clubs: ' || coalesce(string_agg(slug, ', ' order by id), 'none') from run_clubs;
select 'accounts: ' || count(*) from run_users;
select 'directory lodges: ' || count(*) from run_lodges;
select 'halls: ' || coalesce(string_agg(name, ', '), 'none') from run_halls;
select 'provinces: ' || coalesce(string_agg(name, ', '), 'none') from run_provinces;

select pg_temp.purge('clubs', 'id', (select array_agg(id) from run_clubs), 0);
select pg_temp.purge('lodges', 'id', (select array_agg(id) from run_lodges), 0);
select pg_temp.purge('masonic_halls', 'id', (select array_agg(id) from run_halls), 0);
select pg_temp.purge('provinces', 'id', (select array_agg(id) from run_provinces), 0);
select pg_temp.purge('users', 'id', (select array_agg(id) from run_users), 0);
${APPLY ? 'commit;' : 'rollback;'}
`;

const out = execFileSync('ssh', [...SSH, `cd ~/staging.tracingboard.app && e(){ grep "^$1=" .env | cut -d= -f2- | tr -d '"'; } && PGPASSWORD="$(e DB_PASSWORD)" psql -h 127.0.0.1 -U "$(e DB_USERNAME)" -d "$(e DB_DATABASE)" -qAt -f - 2>&1`], { input: sql }).toString();

const gone = new Map();
for (const line of out.split('\n')) {
    const m = line.match(/NOTICE:\s+gone (\S+) (\d+)/);
    if (m) gone.set(m[1], (gone.get(m[1]) || 0) + Number(m[2]));
    else if (line.trim()) console.log(line);
}
console.log(`\n${APPLY ? 'Removed' : 'Would remove (dry run, nothing changed)'}:`);
for (const [table, n] of [...gone].sort((a, b) => b[1] - a[1])) console.log(`  ${String(n).padStart(6)}  ${table}`);

// Built website versions are kept on disk per club id (storage/app/sites/{id}); drop the folders of clubs that are gone.
const remote = (cmd, input) => execFileSync('ssh', [...SSH, cmd], { input }).toString().trim();
const folders = remote('ls ~/staging.tracingboard.app/storage/app/sites').split('\n').filter((f) => /^\d+$/.test(f));
const kept = folders.length ? remote(`cd ~/staging.tracingboard.app && e(){ grep "^$1=" .env | cut -d= -f2- | tr -d '"'; } && PGPASSWORD="$(e DB_PASSWORD)" psql -h 127.0.0.1 -U "$(e DB_USERNAME)" -d "$(e DB_DATABASE)" -qAt -c "select id from clubs where id in (${folders.join(',')})"`).split('\n') : [];
const orphans = folders.filter((f) => !kept.includes(f));
if (orphans.length) {
    console.log(`${APPLY ? 'Removed' : 'Would remove'} website versions of clubs that are gone: ${orphans.join(', ')}`);
    if (APPLY) remote(`cd ~/staging.tracingboard.app/storage/app/sites && rm -rf ${orphans.join(' ')}`);
}
