export type RecipientType = 'all_customers' | 'segment';

/**
 * "All customers" is a selection of only the WooCommerce Customers list. The
 * same selection made in the segment field stays there, so the field doesn't
 * disappear while the merchant adds more lists.
 */
export function getRecipientType(
  selectedSegmentIds: (string | number)[],
  wooCustomersSegmentId: string | undefined,
  chosenType: RecipientType | null,
): RecipientType {
  const isOnlyWooCustomers =
    wooCustomersSegmentId !== undefined &&
    selectedSegmentIds.length === 1 &&
    selectedSegmentIds[0].toString() === wooCustomersSegmentId.toString();

  if (!isOnlyWooCustomers) {
    return 'segment';
  }
  return chosenType ?? 'all_customers';
}
