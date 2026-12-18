import AdminDialog, { AdminDialogTitle } from "@/components/admin/AdminDialog";
import { useState, useEffect } from "react";
import { apiFetch } from "@/lib/api";
import { toast } from "sonner";
import { Plus, Edit2, Trash2, X } from "lucide-react";
import { normalizeMediaUrl } from "@/lib/media";
import ImageUpload from "@/components/admin/ImageUpload";
import VideoEditor from "@/components/admin/VideoEditor";
import SectionTemplateEditor from "@/components/admin/SectionTemplateEditor";
import { SortableTableHeader, sortRows, useTableSort } from "@/components/admin/SortableTableHeader";

export default function AdminBlog() {
    const [posts, setPosts] = useState<any[]>([]);
    const [loading, setLoading] = useState(true);

    const [isEditing, setIsEditing] = useState(false);
    const [isUploadingVideo, setIsUploadingVideo] = useState(false);
    const [currentPost, setCurrentPost] = useState<any>(null);

    const [searchTerm, setSearchTerm] = useState("");
    const [categoryFilter, setCategoryFilter] = useState("all");
    const { sort, toggleSort } = useTableSort("published_at", "desc");

    useEffect(() => {
        loadPosts();
    }, []);

    const loadPosts = async () => {
        try {
            const res = await apiFetch<{ data: any[]; last_page: number }>("/admin/blog");
            const remaining = await Promise.all(
                Array.from({ length: Math.max(0, (res.last_page || 1) - 1) }, (_, i) =>
                    apiFetch<{ data: any[] }>(`/admin/blog?page=${i + 2}`)
                )
            );
            setPosts([...res.data, ...remaining.flatMap((page) => page.data)]);
        } catch (e) {
            toast.error("Failed to load blog posts");
        } finally {
            setLoading(false);
        }
    };

    const handleDelete = async (id: number) => {
        if (!confirm("Are you sure you want to delete this post?")) return;
        try {
            await apiFetch(`/admin/blog/${id}`, { method: "DELETE" });
            toast.success("Post deleted successfully");
            loadPosts();
        } catch (e) {
            toast.error("Failed to delete post");
        }
    };

    const openEdit = (post: any = null) => {
        setCurrentPost(
            post || {
                title: "",
                image: "",
                image_alt: "",
                videos: [],
                excerpt: "",
                content: "",
                author: "Admin",
                category: "",
                active: true,
                published_at: new Date().toISOString().slice(0, 16),
            }
        );
        setIsUploadingVideo(false);
        setIsEditing(true);
    };

    const handleSave = async (e: React.FormEvent) => {
        e.preventDefault();
        if (isUploadingVideo) return;
        try {
            if (currentPost.id) {
                await apiFetch(`/admin/blog/${currentPost.id}`, {
                    method: "PUT",
                    body: JSON.stringify(currentPost),
                });
                toast.success("Post updated");
            } else {
                await apiFetch("/admin/blog", {
                    method: "POST",
                    body: JSON.stringify(currentPost),
                });
                toast.success("Post created");
            }
            setIsEditing(false);
            loadPosts();
        } catch (err: any) {
            toast.error(err.message || "Failed to save post");
        }
    };

    const filteredPosts = sortRows(posts
        .filter((p) => {
            const matchesSearch =
                p.title.toLowerCase().includes(searchTerm.toLowerCase()) ||
                (p.author || "").toLowerCase().includes(searchTerm.toLowerCase());
            const matchesCategory = categoryFilter === "all" || p.category === categoryFilter;
            return matchesSearch && matchesCategory;
        }), sort.key, sort.direction);

    const uniqueCategories = Array.from(new Set(posts.map(p => p.category).filter(Boolean)));

    if (loading) return <div>Loading...</div>;

    return (
        <div className="space-y-6">
            <div className="flex flex-wrap justify-between items-center gap-3">
                <h1 className="text-3xl font-bold font-sans text-[#10275c]">Blog Posts</h1>
                <div className="flex flex-wrap gap-2">
                <button
                    onClick={() => openEdit()}
                    className="flex items-center gap-2 rounded bg-orange px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-orange-hover"
                >
                    <Plus className="h-4 w-4" /> Add Post
                </button>
                </div>
            </div>

            <div className="flex flex-col lg:flex-row gap-4 mb-4">
                <input
                    type="text"
                    aria-label="Search posts"
                    placeholder="Search posts..."
                    value={searchTerm}
                    onChange={(e) => setSearchTerm(e.target.value)}
                    className="h-10 px-4 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary w-full lg:w-80 text-sm"
                />
                <div className="flex flex-col sm:flex-row gap-4 w-full lg:w-auto">
                    <select
                        aria-label="Filter by category"
                        value={categoryFilter}
                        onChange={(e) => setCategoryFilter(e.target.value)}
                        className="h-10 px-4 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary text-sm bg-white flex-1 sm:flex-none"
                    >
                        <option value="all">All Categories</option>
                        {[...new Set(posts.map(p => p.category))].filter(Boolean).map(c => (
                            <option key={c} value={c}>{c}</option>
                        ))}
                    </select>
                </div>
            </div>

            <div className="rounded-lg bg-white shadow overflow-x-auto">
                <table className="min-w-full divide-y divide-gray-200">
                    <thead className="bg-gray-50">
                        <tr>
                            <SortableTableHeader label="Post" sortKey="title" sort={sort} onSort={toggleSort} />
                            <SortableTableHeader label="Category" sortKey="category" sort={sort} onSort={toggleSort} />
                            <SortableTableHeader label="Date" sortKey="published_at" sort={sort} onSort={toggleSort} />
                            <th className="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                        </tr>
                    </thead>
                    <tbody className="bg-white divide-y divide-gray-200">
                        {filteredPosts.length === 0 ? (
                            <tr>
                                <td colSpan={4} className="px-6 py-10 text-center text-sm text-gray-500">No posts found.</td>
                            </tr>
                        ) : (
                            filteredPosts.map((post) => (
                                <tr key={post.id}>
                                    <td className="px-6 py-4 whitespace-nowrap">
                                        <div className="flex items-center">
                                            <div className="h-10 w-10 flex-shrink-0">
                                                {post.image ? <img className="h-10 w-10 rounded object-cover" src={normalizeMediaUrl(post.image)} alt="" /> : <div className="h-10 w-10 bg-gray-200 rounded"></div>}
                                            </div>
                                            <div className="ml-4">
                                                <div className="text-sm font-medium text-orange">{post.title}</div>
                                                <div className="text-sm text-gray-500">{post.author}</div>
                                            </div>
                                        </div>
                                    </td>
                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                        {post.category || "N/A"}
                                    </td>
                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                        {new Date(post.published_at).toLocaleDateString()}
                                    </td>
                                    <td className="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                        <button aria-label={`Edit ${post.title}`} onClick={() => openEdit(post)} className="text-indigo-600 hover:text-indigo-900 mr-4">
                                            <Edit2 className="h-4 w-4" />
                                        </button>
                                        <button aria-label={`Delete ${post.title}`} onClick={() => handleDelete(post.id)} className="text-red-600 hover:text-red-900">
                                            <Trash2 className="h-4 w-4" />
                                        </button>
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </div>

            {/* Editing Modal */}
            {isEditing && (
                <AdminDialog onClose={() => setIsEditing(false)}>
                    <div className="bg-white rounded-lg shadow-xl w-full max-w-3xl max-h-[90dvh] overflow-y-auto flex flex-col">
                        <div className="flex items-center justify-between p-6 border-b border-gray-100 sticky top-0 bg-white z-10 flex-shrink-0">
                            <AdminDialogTitle className="min-w-0 [overflow-wrap:anywhere] text-xl font-bold font-sans text-[#10275c]">{currentPost.id ? "Edit Post" : "New Post"}</AdminDialogTitle>
                            <button aria-label="Close post editor" onClick={() => setIsEditing(false)} className="text-gray-400 hover:text-gray-500">
                                <X className="h-6 w-6" />
                            </button>
                        </div>
                        <form onSubmit={handleSave} className="flex flex-col">
                            <div className="p-6 space-y-4 flex-1">
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div className="col-span-2">
                                        <label htmlFor="post-title" className="block text-sm font-medium text-gray-700">Title</label>
                                        <input id="post-title"
                                            type="text"
                                            aria-label="Title"
                                            required
                                            value={currentPost.title}
                                            onChange={(e) => setCurrentPost({ ...currentPost, title: e.target.value })}
                                            className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm p-2 border"
                                        />
                                    </div>
                                    <div>
                                        <label htmlFor="post-category" className="block text-sm font-medium text-gray-700">Category</label>
                                        <input id="post-category"
                                            type="text"
                                            value={currentPost.category || ""}
                                            onChange={(e) => setCurrentPost({ ...currentPost, category: e.target.value })}
                                            className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm p-2 border"
                                        />
                                    </div>
                                    <div>
                                        <label htmlFor="post-author" className="block text-sm font-medium text-gray-700">Author</label>
                                        <input id="post-author"
                                            type="text"
                                            value={currentPost.author || ""}
                                            onChange={(e) => setCurrentPost({ ...currentPost, author: e.target.value })}
                                            className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm p-2 border"
                                        />
                                    </div>
                                    <div className="col-span-2">
                                        <ImageUpload
                                            label="Post Image"
                                            value={currentPost.image}
                                            onChange={(url) => setCurrentPost((record: any) => ({
                                                ...record, image: url, image_alt: url === record.image ? record.image_alt : "",
                                            }))}
                                        />
                                    </div>
                                    <div className="col-span-2">
                                        <label htmlFor="blog-image-alt" className="block text-sm font-medium text-gray-700">Cover image alt text</label>
                                        <input
                                            id="blog-image-alt"
                                            type="text"
                                            maxLength={500}
                                            value={currentPost.image_alt || ""}
                                            onChange={(e) => setCurrentPost({ ...currentPost, image_alt: e.target.value })}
                                            placeholder="Describe what the cover photograph shows"
                                            disabled={!currentPost.image}
                                            className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm p-2 border"
                                        />
                                    </div>
                                    <div className="col-span-2">
                                        <label htmlFor="post-excerpt" className="block text-sm font-medium text-gray-700">Excerpt</label>
                                        <textarea id="post-excerpt"
                                            rows={2}
                                            value={currentPost.excerpt || ""}
                                            onChange={(e) => setCurrentPost({ ...currentPost, excerpt: e.target.value })}
                                            className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm p-2 border"
                                        />
                                    </div>
                                    <div className="col-span-2">
                                        <SectionTemplateEditor
                                            templateKind="blog"
                                            layoutOnly
                                            label="Content"
                                            value={currentPost.content || ""}
                                            onChange={(value) => setCurrentPost((post: any) => ({ ...post, content: value }))}
                                        />
                                    </div>
                                    <div className="col-span-2">
                                        <VideoEditor
                                            value={currentPost.videos || []}
                                            onChange={(videos) => setCurrentPost((record: any) => ({ ...record, videos }))}
                                            onUploadingChange={setIsUploadingVideo}
                                        />
                                    </div>
                                    <div className="col-span-2 flex items-center">
                                        <input
                                            type="checkbox"
                                            checked={currentPost.active}
                                            onChange={(e) => setCurrentPost({ ...currentPost, active: e.target.checked })}
                                            className="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                        />
                                        <span className="ml-2 text-sm text-gray-600">Active</span>
                                    </div>
                                </div>
                            </div>
                            <div className="p-4 border-t flex justify-end gap-3 sticky bottom-0 bg-white">
                                <button
                                    type="button"
                                    onClick={() => setIsEditing(false)}
                                    className="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 focus:outline-none"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    disabled={isUploadingVideo}
                                    className="disabled:cursor-wait disabled:opacity-50 rounded-md bg-orange px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-orange-hover focus:outline-none"
                                >
                                    Save Post
                                </button>
                            </div>
                        </form>
                    </div>
                </AdminDialog>
            )}
        </div>
    );
}
