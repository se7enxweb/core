#!/usr/bin/env bash
# Checks, in an installed media demo project, the Exponential Layouts rows the layouts resolver
# reads before it renders a page: the root rule group and its data row (Layouts creates them in
# its migration Version010300, which the installer does not run), and the rules of the front page.
# The queries are those of LayoutResolverQueryHandler::loadRuleGroupData() and matchRules(); the
# project carries the layouts-core files, not its bundle, so they run through dbal:run-sql.
#
# Usage, from the project directory: check_layouts_resolver.sh <label>
label=${1:-check}
root=00000000-0000-0000-0000-000000000000
fail=0

sql() { php bin/console dbal:run-sql "$1" 2>&1; }

expect_text() {
    local out
    out=$(sql "$2")
    if grep -qF -- "$3" <<< "$out"; then echo "PASS $label: $1: $3"; else echo "::error::$label: $1: expected $3"; echo "$out"; fail=1; fi
}

expect_count() {
    local out
    out=$(sql "SELECT COUNT(*) AS row_count FROM $2")
    if grep -qE "(^|[^0-9])$3([^0-9]|$)" <<< "$out"; then echo "PASS $label: $1: $3"; else echo "::error::$label: $1: expected $3"; echo "$out"; fail=1; fi
}

expect_text "root rule group loads by its uuid" \
    "SELECT DISTINCT rg.id, rg.uuid, rg.path, rg.name, rgd.priority FROM nglayouts_rule_group rg INNER JOIN nglayouts_rule_group_data rgd ON rgd.rule_group_id = rg.id WHERE rg.uuid = '$root' AND rg.status = 1 AND rg.parent_id IS NULL AND rgd.enabled = TRUE" \
    "$root"
expect_count "rule groups" "nglayouts_rule_group" 1
expect_count "rule group data rows" "nglayouts_rule_group_data WHERE rule_group_id = 1" 1
expect_count "enabled rules of the root group with a published layout" \
    "nglayouts_rule r INNER JOIN nglayouts_rule_data rd ON rd.rule_id = r.id INNER JOIN nglayouts_layout l ON l.uuid = r.layout_uuid AND l.status = 1 WHERE r.rule_group_id = 1 AND r.status = 1 AND rd.enabled = TRUE" 18
expect_count "rules outside an existing rule group" \
    "nglayouts_rule r LEFT JOIN nglayouts_rule_group g ON g.id = r.rule_group_id AND g.status = 1 WHERE g.id IS NULL" 0

for target in "path_info_prefix|/|Default Layout" "ibexa_location|385|Landing Page / Home"; do
    IFS='|' read -r type value layout <<< "$target"
    expect_text "front page rule ($type $value)" \
        "SELECT r.id, l.name FROM nglayouts_rule r INNER JOIN nglayouts_rule_data rd ON rd.rule_id = r.id INNER JOIN nglayouts_rule_target rt ON r.id = rt.rule_id AND r.status = rt.status INNER JOIN nglayouts_layout l ON l.uuid = r.layout_uuid AND l.status = 1 INNER JOIN nglayouts_rule_group g ON g.id = r.rule_group_id AND g.status = 1 WHERE g.uuid = '$root' AND rd.enabled = TRUE AND r.status = 1 AND rt.type = '$type' AND rt.value = '$value' ORDER BY rd.priority DESC" \
        "$layout"
done

exit $fail
