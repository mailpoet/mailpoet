export type ListingQueryParams = {
  page?: number;
  per_page?: number;
  offset?: number;
  limit?: number;
  orderby?: string;
  order?: 'asc' | 'desc';
  sort_by?: string;
  sort_order?: 'asc' | 'desc';
  search?: string;
  group?: string;
  filter?: Record<string, unknown>;
  // Ask for the column checks in `meta` (see useDataViewsQuery's columnMeta).
  column_meta?: 1;
};

export type ListingMeta = ColumnMeta & {
  count: number;
  pages: number;
};

export type ColumnMeta = {
  // Whether a column has content anywhere in the filtered result, not only
  // on the current page. Sent only by the listings that hide empty columns.
  has_tags?: boolean;
  has_several_lists?: boolean;
};

export type ListingFilterOption = {
  label: string;
  value: string | number;
};

export type ListingFilters = Record<string, ListingFilterOption[]>;

export type ListingGroup = {
  name: string;
  label: string;
  count: number;
};

export type ListingResponse<T> = {
  items: T[];
  meta: ListingMeta;
  filters?: ListingFilters;
  groups?: ListingGroup[];
};

export type ListingEnvelope<T> = {
  data: ListingResponse<T>;
};
