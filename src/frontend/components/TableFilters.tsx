import React from 'react';

type Props<T extends string> = {
  id: string;
  search: string;
  searchLabel: string;
  searchPlaceholder: string;
  onSearchChange: (value: string) => void;
  filter: T;
  filterLabel: string;
  filterOptions: { value: T; label: string }[];
  onFilterChange: (value: T) => void;
};

const TableFilters = <T extends string>({
  id, search, searchLabel, searchPlaceholder, onSearchChange,
  filter, filterLabel, filterOptions, onFilterChange,
}: Props<T>) => (
  <div className="row g-3 mb-4">
    <div className="col-md-8">
      <label className="form-label" htmlFor={`${id}-search`}>{searchLabel}</label>
      <input
        id={`${id}-search`}
        className="form-control"
        placeholder={searchPlaceholder}
        value={search}
        onChange={(event) => onSearchChange(event.target.value)}
      />
    </div>
    <div className="col-md-4">
      <label className="form-label" htmlFor={`${id}-filter`}>{filterLabel}</label>
      <select
        id={`${id}-filter`}
        className="form-select"
        value={filter}
        onChange={(event) => {
          const option = filterOptions.find((item) => item.value === event.target.value);
          if (option) onFilterChange(option.value);
        }}
      >
        {filterOptions.map((option) => (
          <option key={option.value} value={option.value}>{option.label}</option>
        ))}
      </select>
    </div>
  </div>
);

export default TableFilters;
