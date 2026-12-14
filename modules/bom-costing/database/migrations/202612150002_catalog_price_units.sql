-- The selected auxiliary/resource catalog entry is the single source of unit.
-- Re-label existing price and BOM result snapshots from that catalog unit only;
-- numeric prices, quantities, and calculated amounts are intentionally unchanged.

UPDATE project_cost_prices p
JOIN Auxiliary_Materials a ON a.aux_id = p.aux_id
SET p.pricing_unit = a.unit
WHERE p.aux_id IS NOT NULL AND p.pricing_unit <> a.unit;

UPDATE project_cost_prices p
JOIN resource_catalog c ON c.catalog_id = p.catalog_id
SET p.pricing_unit = c.unit
WHERE p.catalog_id IS NOT NULL AND p.pricing_unit <> c.unit;

UPDATE shared_cost_baselines b
JOIN Auxiliary_Materials a ON a.aux_id = b.aux_id
SET b.pricing_unit = a.unit
WHERE b.aux_id IS NOT NULL AND b.pricing_unit <> a.unit;

UPDATE shared_cost_baselines b
JOIN resource_catalog c ON c.catalog_id = b.catalog_id
SET b.pricing_unit = c.unit
WHERE b.catalog_id IS NOT NULL AND b.pricing_unit <> c.unit;

UPDATE cost_line_results r
JOIN project_cost_prices p
  ON p.price_id = r.project_cost_price_id AND p.project_id = r.project_id
JOIN Auxiliary_Materials a ON a.aux_id = p.aux_id
SET r.pricing_unit = a.unit
WHERE p.aux_id IS NOT NULL AND r.pricing_unit <> a.unit;

UPDATE cost_line_results r
JOIN project_cost_prices p
  ON p.price_id = r.project_cost_price_id AND p.project_id = r.project_id
JOIN resource_catalog c ON c.catalog_id = p.catalog_id
SET r.pricing_unit = c.unit
WHERE p.catalog_id IS NOT NULL AND r.pricing_unit <> c.unit;

UPDATE cost_line_results r
JOIN shared_cost_baselines b ON b.baseline_id = r.shared_cost_baseline_id
JOIN Auxiliary_Materials a ON a.aux_id = b.aux_id
SET r.pricing_unit = a.unit
WHERE b.aux_id IS NOT NULL AND r.pricing_unit <> a.unit;

UPDATE cost_line_results r
JOIN shared_cost_baselines b ON b.baseline_id = r.shared_cost_baseline_id
JOIN resource_catalog c ON c.catalog_id = b.catalog_id
SET r.pricing_unit = c.unit
WHERE b.catalog_id IS NOT NULL AND r.pricing_unit <> c.unit;
