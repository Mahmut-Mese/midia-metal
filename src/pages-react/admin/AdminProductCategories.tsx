import AdminDialog, { AdminDialogTitle } from "@/components/admin/AdminDialog";
import { useState, useEffect } from "react";
import { apiFetch } from "@/lib/api";
import { toast } from "sonner";
import { Plus, Edit2, Trash2, X } from "lucide-react";
import { normalizeMediaUrl } from "@/lib/media";
import ImageUpload from "@/components/admin/ImageUpload";
import { SortableTableHeader, sortRows, useTableSort } from "@/components/admin/SortableTableHeader";

export default function AdminProductCategories() {
    const [categories, setCategories] = useState<any[]>([]);
    const [loading, setLoading] = useState(true);

    const [isEditing, setIsEditing] = useState(false);
    const [currentCategory, setCurrentCategory] = useState<any>(null);

    const [searchTerm, setSearchTerm] = useState("");
    const { sort, toggleSort } = useTableSort("name");

    useEffect(() => {
        loadCategories();
    }, []);

    const loadCategories = async () => {
        try {
            const res = await apiFetch<any[]>("/admin/product-categories");
            setCategories(res);
        } catch (e) {
            toast.error("Failed to load categories");
        } finally {
            setLoading(false);
        }
    };

    const handleDelete = async (id: number) => {
        if (!confirm("Are you sure you want to delete this category?")) return;
        try {
            await apiFetch(`/admin/product-categories/${id}`, { method: "DELETE" });
            toast.success("Category deleted");
            loadCategories();
        } catch (e) {
            toast.error("Failed to delete category");
        }
    };

    const openEdit = (category: any = null) => {
        setCurrentCategory(
            category || {
                name: "",
                image: "",
                description: "",
                meta_description: "",
                active: true,
                order: 0,
            }
        );
        setIsEditing(true);
    };

    const handleSave = async (e: React.FormEvent) => {
        e.preventDefault();
        try {
            if (currentCategory.id) {
                await apiFetch(`/admin/product-categories/${currentCategory.id}`, {
                    method: "PUT",
                    body: JSON.stringify(currentCategory),
                });
                toast.success("Category updated");
            } else {
                await apiFetch("/admin/product-categories", {
                    method: "POST",
                    body: JSON.stringify(currentCategory),
                });
                toast.success("Category created");
            }
            setIsEditing(false);
            loadCategories();
        } catch (err: any) {
            toast.error(err.message || "Failed to save category");
        }
    };

    const filteredCategories = sortRows(
        categories.filter((c) => c.name.toLowerCase().includes(searchTerm.toLowerCase())),
        sort.key,
        sort.direction,
    );

    if (loading) return <div>Loading...</div>;

    return (
        <div className="space-y-6">
            <div className="flex justify-between items-center">
                <h1 className="text-3xl font-bold font-sans text-[#10275c]">Product Categories</h1>
                <button
                    onClick={() => openEdit()}
                    className="flex items-center gap-2 rounded bg-orange px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-orange-hover"
                >
                    <Plus className="h-4 w-4" /> Add Category
                </button>
            </div>

            <div className="flex flex-col lg:flex-row gap-4 mb-4">
                <input
                    type="text"
                    aria-label="Search categories"
                    placeholder="Search categories..."
                    value={searchTerm}
                    onChange={(e) => setSearchTerm(e.target.value)}
                    className="h-10 px-4 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary w-full lg:w-80 text-sm"
                />
            </div>

            <div className="rounded-lg bg-white shadow overflow-x-auto">
                <table className="min-w-full divide-y divide-gray-200">
                    <thead className="bg-gray-50">
                        <tr>
                            <SortableTableHeader label="Category" sortKey="name" sort={sort} onSort={toggleSort} />
                            <SortableTableHeader label="Products Count" sortKey="products_count" sort={sort} onSort={toggleSort} />
                            <SortableTableHeader label="Status" sortKey="active" sort={sort} onSort={toggleSort} />
                            <th className="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                        </tr>
                    </thead>
                    <tbody className="bg-white divide-y divide-gray-200">
                        {filteredCategories.length === 0 ? (
                            <tr>
                                <td colSpan={4} className="px-6 py-10 text-center text-sm text-gray-500">No categories found.</td>
                            </tr>
                        ) : (
                            filteredCategories.map((category) => (
                                <tr key={category.id}>
                                    <td className="px-6 py-4 whitespace-nowrap">
                                        <div className="flex items-center">
                                            <div className="h-10 w-10 flex-shrink-0">
                                                {category.image ? <img className="h-10 w-10 rounded object-cover" src={normalizeMediaUrl(category.image)} alt="" /> : <div className="h-10 w-10 bg-gray-200 rounded"></div>}
                                            </div>
                                            <div className="ml-4">
                                                <div className="text-sm font-medium text-gray-900">{category.name}</div>
                                                <div className="text-xs text-gray-500">{category.slug}</div>
                                            </div>
                                        </div>
                                    </td>
                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                        {category.products_count || 0}
                                    </td>
                                    <td className="px-6 py-4 whitespace-nowrap">
                                        <span className={`px-2 inline-flex text-xs leading-5 font-semibold rounded-full ${category.active ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'}`}>
                                            {category.active ? "Active" : "Inactive"}
                                        </span>
                                    </td>
                                    <td className="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                        <button aria-label={`Edit ${category.name}`} onClick={() => openEdit(category)} className="text-indigo-600 hover:text-indigo-900 mr-4">
                                            <Edit2 className="h-4 w-4" />
                                        </button>
                                        <button aria-label={`Delete ${category.name}`} onClick={() => handleDelete(category.id)} className="text-red-600 hover:text-red-900">
                                            <Trash2 className="h-4 w-4" />
                                        </button>
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </div>

            {isEditing && (
                <AdminDialog onClose={() => setIsEditing(false)}>
                    <div className="bg-white rounded-lg shadow-xl w-full max-w-2xl max-h-[90dvh] overflow-y-auto">
                        <div className="flex items-center justify-between p-6 border-b border-gray-100 sticky top-0 bg-white z-10">
                            <AdminDialogTitle className="min-w-0 [overflow-wrap:anywhere] text-xl font-bold font-sans text-[#10275c]">{currentCategory.id ? "Edit Category" : "New Category"}</AdminDialogTitle>
                            <button aria-label="Close category editor" onClick={() => setIsEditing(false)} className="text-gray-400 hover:text-gray-500">
                                <X className="h-6 w-6" />
                            </button>
                        </div>
                        <form onSubmit={handleSave} className="p-6 space-y-4">
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div className="col-span-2">
                                    <label htmlFor="category-name" className="block text-sm font-medium text-gray-700">Name</label>
                                    <input
                                        id="category-name"
                                        type="text"
                                        required
                                        value={currentCategory.name}
                                        onChange={(e) => setCurrentCategory({ ...currentCategory, name: e.target.value })}
                                        className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm p-2 border"
                                    />
                                </div>
                                <div className="col-span-2">
                                    <ImageUpload
                                        label="Category Image"
                                        value={currentCategory.image}
                                        onChange={(url) => setCurrentCategory({ ...currentCategory, image: url })}
                                    />
                                </div>
                                <div className="col-span-2">
                                    <label htmlFor="category-description" className="block text-sm font-medium text-gray-700">Description</label>
                                    <textarea
                                        id="category-description"
                                        rows={3}
                                        value={currentCategory.description || ""}
                                        onChange={(e) => setCurrentCategory({ ...currentCategory, description: e.target.value })}
                                        className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm p-2 border"
                                    />
                                </div>
                                <div className="col-span-2">
                                    <label htmlFor="category-meta-description" className="block text-sm font-medium text-gray-700">Meta description</label>
                                    <textarea
                                        id="category-meta-description"
                                        rows={2}
                                        maxLength={500}
                                        value={currentCategory.meta_description || ""}
                                        onChange={(e) => setCurrentCategory({ ...currentCategory, meta_description: e.target.value })}
                                        aria-describedby="category-meta-help"
                                        className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm p-2 border"
                                    />
                                    <p id="category-meta-help" className="mt-1 text-xs text-gray-500">Summarise this category for search. Leave blank to use a short extract from its description.</p>
                                </div>
                                <label className="col-span-2 flex items-center">
                                    <input
                                        type="checkbox"
                                        checked={currentCategory.active}
                                        onChange={(e) => setCurrentCategory({ ...currentCategory, active: e.target.checked })}
                                        className="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                    />
                                    <span className="ml-2 text-sm text-gray-600">Active</span>
                                </label>
                            </div>
                            <div className="pt-4 border-t flex justify-end gap-3 sticky bottom-0 bg-white shadow-[0_-5px_15px_-5px_rgba(0,0,0,0.05)] pb-4">
                                <button
                                    type="button"
                                    onClick={() => setIsEditing(false)}
                                    className="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 focus:outline-none"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    className="rounded-md bg-orange px-4 py-2 text-sm font-medium text-white shadow-sm hover:focus:outline-none"
                                >
                                    Save Category
                                </button>
                            </div>
                        </form>
                    </div>
                </AdminDialog>
            )}
        </div>
    );
}
